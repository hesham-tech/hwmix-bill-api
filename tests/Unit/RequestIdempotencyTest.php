<?php
namespace Tests\Unit;

require_once dirname(__DIR__).'/Support/IdempotencyHarness.php';

use App\Services\RequestIdempotency;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{Cache, Facade};
use PHPUnit\Framework\TestCase;
use Tests\Support\IdempotencyHarness;

final class RequestIdempotencyTest extends TestCase
{
    private IdempotencyHarness $h;
    private RequestIdempotency $service;
    protected function setUp(): void
    {
        $this->h=new IdempotencyHarness(dirname(__DIR__,2));$this->h->migrate();$this->service=new RequestIdempotency();
    }
    private function runRequest(?Request $request=null,?\Closure $next=null)
    {
        return $this->service->handle($request??$this->h->request(),$next??fn()=>new JsonResponse(['effect'=>$this->h->effect(),'secret'=>'fixture-secret'],201));
    }
    private function code($response): ?string{return json_decode($response->getContent(),true)['code']??null;}
    public function test_same_attempt_replays_identical_encrypted_receipt_without_reexecution(): void
    {
        $first=$this->runRequest();$second=$this->runRequest();
        $this->assertSame(201,$second->getStatusCode());$this->assertSame($first->getContent(),$second->getContent());
        $this->assertSame('true',$second->headers->get('Idempotency-Replayed'));$this->assertSame(1,$this->h->effects());
        $row=$this->h->connection()->table('idempotency_requests')->first();
        $this->assertSame('completed',$row->state);$this->assertStringNotContainsString('fixture-secret',$row->response_body);
        $this->assertStringNotContainsString('fixture-key',json_encode($row));
    }
    public function test_actor_company_and_route_isolate_the_same_key(): void
    {
        $this->runRequest();$this->h->user->id=8;$this->runRequest();
        $this->h->user->active_company_id=2;$this->runRequest();
        $this->runRequest($this->h->request('/api/v1/other'));
        $this->assertSame(4,$this->h->effects());$this->assertSame(4,$this->h->connection()->table('idempotency_requests')->count());
    }
    public function test_conflicting_body_query_permissions_or_branch_never_reexecute(): void
    {
        $this->runRequest();
        $this->assertSame('idempotency_fingerprint_conflict',$this->code($this->runRequest($this->h->request(body:['amount'=>2]))));
        $r=$this->h->request();$r->query->set('currency','USD');$this->assertSame(409,$this->runRequest($r)->getStatusCode());
        $r=$this->h->request(headers:['X-Idempotency-Key'=>'fixture-key','X-Branch-Id'=>'11']);$this->assertSame(409,$this->runRequest($r)->getStatusCode());
        $this->h->user->permissionNames=[];$this->assertSame(409,$this->runRequest()->getStatusCode());$this->assertSame(1,$this->h->effects());
    }
    public function test_headers_aliases_share_one_attempt_and_nested_middleware_executes_once(): void
    {
        $r=$this->h->request(headers:['Idempotency-Key'=>'agent:alias.1']);
        $this->service->handle($r,fn($request)=>(new \Modules\HwnixCash\Http\Middleware\IdempotencyMiddleware())->handle($request,fn()=>new JsonResponse(['id'=>$this->h->effect()])));
        $r=$this->h->request(headers:['X-Idempotency-Key'=>'agent:alias.1']);$this->assertSame(200,$this->runRequest($r)->getStatusCode());
        $r=$this->h->request(headers:['Idempotency-Key'=>'agent:alias.1']);$this->assertSame('HIT - Idempotent',$this->runRequest($r)->headers->get('X-Cache-Lookup'));
        $this->assertSame(1,$this->h->effects());$this->assertFalse($r->attributes->has('durable_idempotency_handled'));
    }
    public function test_invalid_or_differing_headers_are_rejected_before_any_claim_or_handler(): void
    {
        foreach([['Idempotency-Key'=>'bad key'],['X-Idempotency-Key'=>''],['X-Idempotency-Key'=>str_repeat('a',129)],['Idempotency-Key'=>'one','X-Idempotency-Key'=>'two']] as $headers)
            $this->assertSame(422,$this->runRequest($this->h->request(headers:$headers))->getStatusCode());
        $this->assertSame(0,$this->h->effects());$this->assertSame(0,$this->h->connection()->table('idempotency_requests')->count());
    }
    public function test_equivalent_json_object_order_and_upload_content_are_fingerprinted(): void
    {
        $this->runRequest($this->h->request(body:['a'=>1,'b'=>2]));
        $this->assertSame(201,$this->runRequest($this->h->request(body:['b'=>2,'a'=>1]))->getStatusCode());
        $this->assertSame(1,$this->h->effects());
        $files=[];
        try {
            foreach(['first','second'] as $content){$p=tempnam(sys_get_temp_dir(),'idempotency-upload-');file_put_contents($p,$content);$files[]=$p;
                $r=$this->h->request('/api/v1/upload');$r->files->set('file',new \Symfony\Component\HttpFoundation\File\UploadedFile($p,'same.txt','text/plain',null,true));
                $result=$this->runRequest($r);
            }
            $this->assertSame(409,$result->getStatusCode());$this->assertSame(2,$this->h->effects());
        } finally {foreach($files as $p)unlink($p);}
    }
    public function test_cache_loss_or_outage_does_not_lose_the_durable_receipt(): void
    {
        $first=$this->runRequest();Cache::store()->flush();$this->h->faultStore->fault='all';
        $this->assertSame($first->getContent(),$this->runRequest()->getContent());$this->assertSame(1,$this->h->effects());
        $r=$this->h->request('/api/v1/cache-unavailable');$this->assertSame(201,$this->runRequest($r)->getStatusCode());$this->assertSame(2,$this->h->effects());
    }
    public function test_cache_failure_after_commit_returns_success_and_retry_does_not_repeat_effect(): void
    {
        $this->h->faultStore->fault='write';$first=$this->runRequest();$this->assertSame(201,$first->getStatusCode());
        $this->assertSame($first->getContent(),$this->runRequest()->getContent());$this->assertSame(1,$this->h->effects());
    }
    public function test_exception_rolls_back_sql_marks_unknown_and_releases_cache_lock(): void
    {
        try{$this->runRequest(next:function(){$this->h->effect();throw new \LogicException('fixture-handler');});$this->fail('Expected fixture exception');}
        catch(\LogicException $e){$this->assertSame('fixture-handler',$e->getMessage());}
        $this->assertSame(0,$this->h->effects());$row=$this->h->connection()->table('idempotency_requests')->first();$this->assertSame('uncertain',$row->state);
        $lock=Cache::store()->lock('idempotency:v3:'.$row->scope_hash.':lock',120);$this->assertTrue($lock->get());$lock->release();
        $this->assertSame('idempotency_outcome_unknown',$this->code($this->runRequest()));$this->assertSame(0,$this->h->effects());
    }
    public function test_expired_lease_claim_never_reexecutes_and_expired_reply_pruning_keeps_tombstone(): void
    {
        $this->runRequest();$db=$this->h->connection();
        $db->table('idempotency_requests')->update(['state'=>'processing','started_at'=>time()-1000]);Cache::store()->flush();
        $this->assertSame('idempotency_outcome_unknown',$this->code($this->runRequest()));$this->assertSame(1,$this->h->effects());
        $db->table('idempotency_requests')->update(['state'=>'completed','response_expires_at'=>time()-1]);
        $this->assertSame(1,$this->service->pruneExpiredResponses());$this->assertSame(1,$db->table('idempotency_requests')->count());
        $this->assertSame(410,$this->runRequest()->getStatusCode());$this->assertSame(1,$this->h->effects());
    }
    public function test_deadline_and_changed_transaction_boundary_do_not_silently_reopen_attempt(): void
    {
        config(['idempotency.max_processing_seconds'=>0.01]);
        $r=$this->runRequest(next:function(){$this->h->effect();usleep(30000);return new JsonResponse(['ok'=>true]);});
        $this->assertSame('idempotency_processing_deadline',$this->code($r));$this->assertSame(0,$this->h->effects());
        config(['idempotency.max_processing_seconds'=>90]);
        $request=$this->h->request('/api/v1/boundary');
        try{$this->runRequest($request,function(){$this->h->effect();$this->h->connection()->commit();return new JsonResponse(['ok'=>true]);});$this->fail('boundary failure expected');}
        catch(\RuntimeException $e){$this->assertStringContainsString('transaction boundary',$e->getMessage());}
        $this->assertSame(1,$this->h->effects());$this->assertSame(409,$this->runRequest($request)->getStatusCode());$this->assertSame(1,$this->h->effects());
    }
    public function test_bounded_replies_do_not_store_cookies_and_unreplayable_response_never_reruns(): void
    {
        $this->runRequest(next:function(){$this->h->effect();$r=new JsonResponse(['ok'=>true]);$r->headers->set('Set-Cookie','fixture-cookie');return $r;});
        $this->assertFalse($this->runRequest()->headers->has('Set-Cookie'));
        config(['idempotency.max_response_bytes'=>8]);$r=$this->h->request('/api/v1/large');$this->runRequest($r);
        $this->assertSame(410,$this->runRequest($r)->getStatusCode());$this->assertSame(2,$this->h->effects());
    }
    public function test_missing_schema_fails_before_mutation_and_nonempty_migration_rollback_is_refused(): void
    {
        $migration=require dirname(__DIR__,2).'/database/migrations/2026_12_02_000001_create_idempotency_requests_table.php';
        $migration->down();$this->assertSame(503,$this->runRequest()->getStatusCode());$this->assertSame(0,$this->h->effects());
        $migration->up();$this->runRequest();
        $this->expectException(\RuntimeException::class);$migration->down();
    }
    public function test_native_domains_safe_methods_guests_and_missing_keys_keep_their_own_workflow(): void
    {
        $handler=fn()=>new JsonResponse(['ok'=>true]);
        foreach(['/api/v1/store/orders','/api/v1/payments/process','/api/v1/vendor/store/orders','/api/v1/admin/store/refunds'] as $path)
            $this->assertSame(200,$this->runRequest($this->h->request($path,headers:['X-Idempotency-Key'=>'x','Idempotency-Key'=>'y']),$handler)->getStatusCode());
        $this->runRequest($this->h->request(headers:[]),$handler);
        $r=$this->h->request();$r->setUserResolver(fn()=>null);$this->runRequest($r,$handler);
        $this->runRequest($this->h->request(method:'GET'),$handler);
        $this->assertSame(0,$this->h->connection()->table('idempotency_requests')->count());
        $this->assertSame(422,$this->runRequest($this->h->request('/api/v1/backups/7/restore'))->getStatusCode());
        $this->assertSame(201,$this->runRequest($this->h->request('/api/v1/payments/7',method:'PUT'))->getStatusCode());
    }
    public function test_outer_transactions_fail_closed_but_balanced_nested_business_transactions_work(): void
    {
        $this->h->connection()->beginTransaction();
        $this->assertSame('idempotency_outer_transaction',$this->code($this->runRequest()));
        $this->assertSame(0,$this->h->effects());$this->h->connection()->rollBack();
        $r=$this->runRequest(next:fn()=>$this->h->connection()->transaction(fn()=>new JsonResponse(['id'=>$this->h->effect()],201)));
        $this->assertSame(201,$r->getStatusCode());$this->assertSame(1,$this->h->effects());
    }
    public function test_server_errors_rollback_sql_and_cannot_be_retried_into_another_effect(): void
    {
        $r=$this->runRequest(next:function(){$this->h->effect();return new JsonResponse(['error'=>'fixture'],500);});
        $this->assertSame(500,$r->getStatusCode());$this->assertNotNull($r->headers->get('Idempotency-Reference'));$this->assertSame(0,$this->h->effects());
        $this->assertSame(409,$this->runRequest()->getStatusCode());$this->assertSame(0,$this->h->effects());
    }
    public function test_cache_tampering_and_corrupt_receipts_never_grant_a_fresh_execution(): void
    {
        $first=$this->runRequest();$row=$this->h->connection()->table('idempotency_requests')->first();
        Cache::store()->put('idempotency:v3:'.$row->scope_hash,'fixture-cache-poison',3600);
        $this->assertSame($first->getContent(),$this->runRequest()->getContent());
        Cache::store()->flush();$this->h->connection()->table('idempotency_requests')->update(['response_body'=>'fixture-corruption']);
        $this->assertSame(503,$this->runRequest()->getStatusCode());$this->assertSame(1,$this->h->effects());
    }
    public function test_empty_success_and_separate_confirmed_restore_without_header_keep_their_contract(): void
    {
        $this->runRequest(next:function(){$this->h->effect();return new \Symfony\Component\HttpFoundation\Response('',204);});
        $this->assertSame(204,$this->runRequest()->getStatusCode());$this->assertSame(1,$this->h->effects());
        $r=$this->h->request('/api/v1/backups/7/restore',headers:[]);
        $this->assertSame(201,$this->runRequest($r)->getStatusCode());$this->assertSame(1,$this->h->connection()->table('idempotency_requests')->count());
    }

    public function test_equivalent_url_encoding_cannot_open_a_second_attempt(): void
    {
        $one=$this->runRequest($this->h->request('/api/v1/fixture-item'));
        $two=$this->runRequest($this->h->request('/api/v1/fixture%2Ditem'));
        $this->assertSame($one->getContent(),$two->getContent());$this->assertSame(1,$this->h->effects());
        $this->assertStringContainsString('no-store',$one->headers->get('Cache-Control'));
    }

    public function test_mobile_company_context_requires_access_and_cannot_replay_another_context(): void
    {
        $one=$this->runRequest();$header=['X-Idempotency-Key'=>'fixture-key','X-HWNIX-COMPANY'=>'2'];
        $this->assertSame(403,$this->runRequest($this->h->request(headers:$header))->getStatusCode());
        $this->h->connection()->table('company_user')->insert(['company_id'=>2,'user_id'=>7,'status'=>'active']);
        $two=$this->runRequest($this->h->request(headers:$header));$this->assertSame(201,$two->getStatusCode());
        $this->assertNotSame($one->getContent(),$two->getContent());$this->assertSame(2,$this->h->effects());
        $this->assertSame($one->getContent(),$this->runRequest()->getContent());
        $row=$this->h->connection()->table('idempotency_requests')->where('company_id',2)->first();
        $this->assertSame(1,$row->active_company_id);$this->assertSame(1,$this->h->user->active_company_id);
        $this->h->connection()->table('company_user')->where('company_id',2)->update(['status'=>'inactive']);
        $this->assertSame(403,$this->runRequest($this->h->request(headers:$header))->getStatusCode());
        $this->h->user->permissionNames=['admin.super'];$header['X-Idempotency-Key']='root-context';
        $this->assertSame(201,$this->runRequest($this->h->request(headers:$header))->getStatusCode());
        $header['X-HWNIX-COMPANY']='bad';$this->assertSame(422,$this->runRequest($this->h->request(headers:$header))->getStatusCode());
    }

    public function test_default_rollback_policy_preserves_even_an_empty_ledger(): void
    {
        config(['idempotency.allow_empty_rollback'=>false]);
        $migration=require dirname(__DIR__,2).'/database/migrations/2026_12_02_000001_create_idempotency_requests_table.php';
        try{$migration->down();$this->fail('Default ledger rollback must be refused.');}catch(\RuntimeException $e){$this->assertStringContainsString('disabled',$e->getMessage());}
        $this->assertSame(201,$this->runRequest()->getStatusCode());
    }

    protected function tearDown(): void
    {
        $this->h->connection()->disconnect();Facade::clearResolvedInstances();Facade::setFacadeApplication(null);parent::tearDown();
    }
}
