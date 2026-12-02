<?php
namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\{DB, Hash, Log, RateLimiter};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Account recovery deliberately bypasses tenant scopes; no untrusted company is consulted. */
final class PasswordRecovery
{
    public const INVALID = 'رمز التحقق غير صالح أو منتهي، اطلب رمزًا جديدًا.';
    private const PREFIX = 'otp-v1:';

    public function issue(string $email): ?array
    {
        return DB::transaction(function () use ($email) {
            $user = DB::table('users')->where('email', $email)->lockForUpdate()->first();
            $this->limit('send', $user->email ?? $email, 3, 900);
            if (!$user) return null;
            $otp = (string) random_int(100000, 999999);
            DB::table('password_reset_tokens')->updateOrInsert(['email'=>$user->email],
                ['token'=>self::PREFIX.Hash::make($otp), 'created_at'=>now()]);
            return [$user, $otp];
        }, 3);
    }

    public function verify(string $email, string $otp): bool
    {
        $valid = DB::transaction(fn () => $this->checkedAccount($email, $otp) !== null, 3);
        if (!$valid) throw ValidationException::withMessages(['otp'=>self::INVALID]);
        return true; // A preview never consumes the code or authorizes a later reset.
    }

    public function reset(string $email, string $otp, string $password): void
    {
        $completed = DB::transaction(function () use ($email, $otp, $password) {
            $user = $this->checkedAccount($email, $otp);
            if (!$user) return false; // Commit failed-attempt counters even with a database cache.
            $db = DB::connection();
            // Refuse partial revocation. The project default is database sessions on this connection.
            if (config('session.driver') !== 'database'
                || DB::connection(config('session.connection'))->getName() !== $db->getName()) {
                throw new \RuntimeException('Unsupported recovery session storage.');
            }
            $tokenModel = \Laravel\Sanctum\Sanctum::$personalAccessTokenModel;
            $tokens = new $tokenModel;
            if ($tokens->getConnection()->getName() !== $db->getName()) {
                throw new \RuntimeException('Unsupported recovery token storage.');
            }
            // Query builder avoids password-bearing model audit/observer side effects.
            DB::table('users')->where('id',$user->id)->update([
                'password'=>Hash::make($password), 'remember_token'=>bin2hex(random_bytes(30)), 'updated_at'=>now(),
            ]);
            DB::table($tokens->getTable())->where('tokenable_type',Relation::getMorphAlias(User::class))
                ->where('tokenable_id',$user->id)->delete();
            DB::table(config('session.table','sessions'))->where('user_id',$user->id)->delete();
            DB::table('password_reset_tokens')->where('email',$user->email)->delete();
            DB::afterCommit(function () use ($user) {
                try { Log::info('auth.password_recovery_completed',['user_id'=>$user->id]); }
                catch (\Throwable $ignored) {} // A log outage cannot turn a committed reset into a retry.
            });
            return true;
        }, 3);
        if (!$completed) throw ValidationException::withMessages(['otp'=>self::INVALID]);
    }

    private function checkedAccount(string $email, string $otp): ?object
    {
        // Every issue/verify/reset takes locks in user -> reset-token order.
        $user = DB::table('users')->where('email',$email)->lockForUpdate()->first();
        $this->limit('check', $user->email ?? $email, 5, 900);
        $row = $user ? DB::table('password_reset_tokens')->where('email',$user->email)->lockForUpdate()->first() : null;
        $valid = false;
        if ($row && $row->created_at !== null && preg_match('/^[0-9]{6}$/D',$otp) && str_starts_with($row->token,self::PREFIX)) {
            try {
                $created = Carbon::parse($row->created_at);
                $valid = $created->lte(now()) && $created->gt(now()->subMinutes(15))
                    && Hash::check($otp,substr($row->token,strlen(self::PREFIX)));
            } catch (\RuntimeException|\InvalidArgumentException $ignored) {}
        }
        return $valid ? $user : null;
    }

    private function limit(string $operation, string $email, int $max, int $seconds): void
    {
        $account = 'recovery:'.$operation.':account:'.hash('sha256',strtolower(trim($email)));
        $ip = 'recovery:'.$operation.':ip:'.hash('sha256',(string)request()->ip());
        foreach ([$account=>$max,$ip=>20] as $key=>$limit) {
            if (RateLimiter::tooManyAttempts($key,$limit)) {
                throw new TooManyRequestsHttpException(RateLimiter::availableIn($key),'محاولات كثيرة، يرجى الانتظار قبل المحاولة مجددًا.');
            }
        }
        foreach ([$account,$ip] as $key) RateLimiter::hit($key,$seconds);
    }
}
