<?php
namespace App\Services;

use App\Support\IdempotencyFingerprint;
use Closure;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{Cache, Crypt, DB, Log};
use Symfony\Component\HttpFoundation\{Response, StreamedResponse};

/** Durable attempt ownership. Cache expiry or outages never grant another execution. */
final class RequestIdempotency
{
    private const HANDLED = 'durable_idempotency_handled';
    private const TABLE = 'idempotency_requests';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get(self::HANDLED) || $request->isMethodSafe() || $this->nativeProtocol($request)) return $next($request);
        $keys = [$request->header('X-Idempotency-Key'), $request->header('Idempotency-Key')];
        if (($keys[0] === null && $keys[1] === null) || !$request->user()) return $next($request);
        foreach (['X-Idempotency-Key','Idempotency-Key'] as $name) {
            if (count($request->headers->all($name)) > 1) return $this->error(422, 'idempotency_invalid_key');
        }
        if (($keys[0] !== null && $keys[1] !== null && $keys[0] !== $keys[1])
            || !preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', (string) ($keys[0] ?? $keys[1]))) return $this->error(422, 'idempotency_invalid_key');
        // A database restore can erase its own guard; it must use the separate confirmed backup workflow.
        if ($request->is('api/v1/backups/*/restore')) return $this->error(422, 'idempotency_unsupported_operation');
        $user = $request->user();
        $activeCompany = $user->active_company_id ? (int) $user->active_company_id : null;
        try { $company = $this->companyContext($request, $activeCompany); }
        catch (\InvalidArgumentException $e) { return $this->error(422,'idempotency_invalid_company_context'); }
        catch (\Illuminate\Auth\Access\AuthorizationException $e) { return $this->error(403,'idempotency_company_forbidden'); }
        catch (\Throwable $e) { return $this->error(503,'idempotency_context_unavailable'); }
        $branch = (string) ($user->branch_id ?? '');
        $scope = hash('sha256', json_encode(['http-v3',(string)$user->getAuthIdentifier(),$activeCompany,$company,$branch,$request->method(),$request->decodedPath(),$keys[0] ?? $keys[1]], JSON_THROW_ON_ERROR));
        try { $fingerprint = IdempotencyFingerprint::make($request); }
        catch (\JsonException|\InvalidArgumentException $e) { return $this->error(422, 'idempotency_invalid_payload', $scope); }
        catch (\Throwable $e) { return $this->error(503, 'idempotency_fingerprint_unavailable', $scope); }
        try {
            $connection = DB::connection();
            $existing = $connection->table(self::TABLE)->where('scope_hash',$scope)->first();
            if ($existing) return $this->replay($existing,$fingerprint,$scope,$keys[1] !== null);
            // A pre-existing outer transaction cannot durably commit the write-ahead claim.
            if ($connection->transactionLevel() !== 0) return $this->error(503,'idempotency_outer_transaction',$scope);
        } catch (\Throwable $e) { return $this->error(503,'idempotency_storage_unavailable',$scope); }

        $lock = null; $acquired = false;
        try {
            try {
                $lock = Cache::store(config('idempotency.cache_store'))->lock('idempotency:v3:'.$scope.':lock',(int)config('idempotency.lock_seconds',120));
                $acquired = $lock->get();
                if (!$acquired) {
                    $existing = $connection->table(self::TABLE)->where('scope_hash',$scope)->first();
                    return $existing ? $this->replay($existing,$fingerprint,$scope,$keys[1] !== null) : $this->error(409,'idempotency_in_progress',$scope);
                }
            } catch (\Throwable $e) {
                $this->notice('cache_lock_unavailable',$scope);
                // The atomic durable insert below remains the cross-worker arbiter.
            }
            $owner = bin2hex(random_bytes(16)); $now = time();
            try {
                $connection->table(self::TABLE)->insert([
                    'scope_hash'=>$scope, 'request_hash'=>$fingerprint, 'owner_token'=>$owner,
                    'actor_id'=>$user->getAuthIdentifier(), 'company_id'=>$company, 'active_company_id'=>$activeCompany, 'branch_scope'=>$branch,
                    'handler'=>substr((string)$request->route()?->getActionName(),0,255),
                    'state'=>'processing', 'started_at'=>$now,
                    'created_at'=>gmdate('Y-m-d H:i:s',$now), 'updated_at'=>gmdate('Y-m-d H:i:s',$now),
                ]);
            } catch (\Throwable $e) {
                try { $existing = $connection->table(self::TABLE)->where('scope_hash',$scope)->first(); }
                catch (\Throwable $ignored) { return $this->error(503,'idempotency_storage_unavailable',$scope); }
                return $existing ? $this->replay($existing,$fingerprint,$scope,$keys[1] !== null) : $this->error(503,'idempotency_storage_unavailable',$scope);
            }
            $request->attributes->set(self::HANDLED,true);
            $started = hrtime(true); $failureResponse = null;
            try {
                $connection->beginTransaction();
                $response = $next($request);
                if ($response->getStatusCode() >= 500) {
                    $failureResponse = $response;
                    throw new \RuntimeException('Handler returned a server error.');
                }
                if ($connection->transactionLevel() !== 1 || !$connection->getPdo()->inTransaction()) {
                    throw new \RuntimeException('Handler changed the transaction boundary.');
                }
                $elapsed = (hrtime(true)-$started)/1e9;
                if ($elapsed > (float)config('idempotency.max_processing_seconds',90)) {
                    $failureResponse = $this->error(503,'idempotency_processing_deadline',$scope);
                    throw new \RuntimeException('Idempotency processing deadline exceeded.');
                }
                if ($elapsed >= (int)config('idempotency.lock_seconds',120)) $this->notice('cache_lease_elapsed',$scope);
                $payload = $this->encode($response);
                $state = $response instanceof StreamedResponse ? 'uncertain' : ($payload === null ? 'unreplayable' : 'completed');
                $changed = $connection->table(self::TABLE)->where('scope_hash',$scope)->where('owner_token',$owner)->where('state','processing')->update([
                    'state'=>$state, 'response_status'=>$response->getStatusCode(), 'response_body'=>$payload,
                    'response_hash'=>$payload === null ? null : hash('sha256',$payload),
                    'response_expires_at'=>$now+(int)config('idempotency.reply_ttl_seconds',86400),
                    'updated_at'=>gmdate('Y-m-d H:i:s'),
                ]);
                if ($changed !== 1) throw new \RuntimeException('Durable claim ownership changed.');
                $connection->commit();
                // Business effects and encrypted receipt are now durable together; cache is optional.
                if ($payload !== null) $this->cache($scope,$payload);
                $response->headers->set('Idempotency-Reference',$scope);
                $response->headers->set('Cache-Control','private, no-store');
                return $response;
            } catch (\Throwable $e) {
                $this->notice('outcome_unknown',$scope);
                try { if ($connection->transactionLevel() > 0) $connection->rollBack(0); }
                catch (\Throwable $ignored) { $this->notice('rollback_unavailable',$scope); }
                try {
                    $connection->table(self::TABLE)->where('scope_hash',$scope)->where('owner_token',$owner)->where('state','processing')
                        ->update(['state'=>'uncertain','updated_at'=>gmdate('Y-m-d H:i:s')]);
                } catch (\Throwable $ignored) { $this->notice('outcome_update_unavailable',$scope); }
                if ($failureResponse) {
                    $failureResponse->headers->set('Idempotency-Reference',$scope);
                    $failureResponse->headers->set('Cache-Control','private, no-store');
                    return $failureResponse;
                }
                throw $e;
            } finally { $request->attributes->remove(self::HANDLED); }
        } finally {
            if ($lock && $acquired) {
                try { $lock->release(); } catch (\Throwable $e) { $this->notice('cache_release_unavailable',$scope); }
            }
        }
    }

    private function companyContext(Request $request, ?int $active): ?int
    {
        if (!$request->hasHeader('X-HWNIX-COMPANY')) return $active;
        $header=$request->header('X-HWNIX-COMPANY');
        if (count($request->headers->all('X-HWNIX-COMPANY')) !== 1 || !ctype_digit((string)$header)
            || strlen($header) > 19 || (int)$header < 1) throw new \InvalidArgumentException('Invalid company context.');
        $company=(int)$header;
        if (!DB::table('companies')->where('id',$company)->whereNull('deleted_at')->exists()) throw new \Illuminate\Auth\Access\AuthorizationException();
        if ($company !== $active) {
            $user=$request->user();
            $root=method_exists($user,'checkPermissionTo') && $user->checkPermissionTo(perm_key('admin.super'));
            if (!$root && !DB::table('company_user')->where('company_id',$company)->where('user_id',$user->getAuthIdentifier())->where('status','active')->exists()) {
                throw new \Illuminate\Auth\Access\AuthorizationException();
            }
        }
        // Bind both active identity and validated mobile context; never persist or silently switch them.
        return $company;
    }

    private function nativeProtocol(Request $request): bool
    {
        return $request->is('api/v1/store/*','api/v1/vendor/store/*','api/v1/admin/store/*',
            'api/v1/payments/process','api/v1/payments/webhook/*','api/v1/payments/callback/*');
    }
    private function encode(Response $response): ?string
    {
        if ($response instanceof StreamedResponse) return null;
        $body = $response->getContent();
        if (!is_string($body) || strlen($body) > (int)config('idempotency.max_response_bytes',262144)) return null;
        if ($response->getStatusCode() !== 204) {
            if (!str_contains(strtolower((string)$response->headers->get('Content-Type')),'json')) return null;
            json_decode($body);
            if (json_last_error() !== JSON_ERROR_NONE) return null;
        }
        $headers=[];
        foreach (['Content-Type'=>256,'Location'=>2048] as $name=>$limit) {
            if (!$response->headers->has($name)) continue;
            $value=$response->headers->get($name);
            if (strlen($value) > $limit) return null;
            $headers[$name]=$value;
        }
        return Crypt::encryptString(json_encode(['body'=>base64_encode($body),'status'=>$response->getStatusCode(),'headers'=>$headers],JSON_THROW_ON_ERROR));
    }
    private function replay(object $row, string $fingerprint, string $scope, bool $legacy): Response
    {
        if (!hash_equals($row->request_hash,$fingerprint)) return $this->error(409,'idempotency_fingerprint_conflict',$scope);
        if ($row->state === 'processing' || $row->state === 'uncertain') {
            $code=$row->state === 'processing' && time()-(int)$row->started_at <= (int)config('idempotency.max_processing_seconds',90)
                ? 'idempotency_in_progress' : 'idempotency_outcome_unknown';
            return $this->error(409,$code,$scope);
        }
        if ($row->response_expires_at !== null && (int)$row->response_expires_at <= time()) return $this->error(410,'idempotency_result_expired',$scope);
        if ($row->state !== 'completed' || !$row->response_body) return $this->error(410,'idempotency_result_unavailable',$scope);
        try {
            $cached=null;
            try { $cached=Cache::store(config('idempotency.cache_store'))->get('idempotency:v3:'.$scope); } catch (\Throwable $e) { $this->notice('cache_read_unavailable',$scope); }
            $payload=is_string($cached) && hash_equals($row->response_hash,hash('sha256',$cached)) ? $cached : $row->response_body;
            if (!hash_equals($row->response_hash,hash('sha256',$payload))) return $this->error(503,'idempotency_receipt_unavailable',$scope);
            $receipt=json_decode(Crypt::decryptString($payload),true,512,JSON_THROW_ON_ERROR);
            $body=base64_decode($receipt['body'],true);
            if (!is_string($body)) return $this->error(503,'idempotency_receipt_unavailable',$scope);
            $response=new Response($body,(int)$receipt['status'],$receipt['headers']);
            $response->headers->set('Idempotency-Replayed','true');$response->headers->set('Idempotency-Reference',$scope);
            $response->headers->set('Cache-Control','private, no-store');
            if ($legacy) $response->headers->set('X-Cache-Lookup','HIT - Idempotent');
            return $response;
        } catch (\Throwable $e) { return $this->error(503,'idempotency_receipt_unavailable',$scope); }
    }
    private function cache(string $scope, string $payload): void
    {
        try { Cache::store(config('idempotency.cache_store'))->put('idempotency:v3:'.$scope,$payload,(int)config('idempotency.reply_ttl_seconds',86400)); }
        catch (\Throwable $e) { $this->notice('cache_write_unavailable',$scope); }
    }
    public function pruneExpiredResponses(int $limit=500): int
    {
        if ($limit < 1 || $limit > 1000) throw new \InvalidArgumentException('Prune limit must be 1..1000.');
        $ids=DB::table(self::TABLE)->where('state','completed')->where('response_expires_at','<=',time())->limit($limit)->pluck('scope_hash');
        return DB::table(self::TABLE)->whereIn('scope_hash',$ids)->update(['state'=>'unreplayable','response_body'=>null,'response_hash'=>null,'updated_at'=>gmdate('Y-m-d H:i:s')]);
    }
    private function error(int $status,string $code,?string $scope=null): JsonResponse
    {
        return new JsonResponse(['status'=>false,'message'=>'لا يمكن إعادة تنفيذ هذه المحاولة تلقائيًا.','code'=>$code,'idempotency_reference'=>$scope],$status,['Cache-Control'=>'private, no-store']);
    }
    private function notice(string $code,string $scope): void
    {
        try { Log::warning('idempotency.'.$code,['reference'=>$scope]); } catch (\Throwable $ignored) {}
    }
}
