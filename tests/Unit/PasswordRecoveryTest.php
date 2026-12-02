<?php
namespace Tests\Unit;
use App\Services\PasswordRecovery;
use App\Actions\Auth\{ResetPasswordAction,VerifyForgotPasswordOtpAction,SendForgotPasswordOtpAction};
use App\Http\Controllers\AuthController;
use App\Http\Requests\Auth\{ForgotPasswordRequest,ResetPasswordRequest};
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
require_once dirname(__DIR__).'/Support/PasswordRecoveryHarness.php';

final class PasswordRecoveryTest extends TestCase
{
    private \Tests\Support\PasswordRecoveryHarness $h;
    private PasswordRecovery $service;
    protected function setUp(): void{$this->h=new \Tests\Support\PasswordRecoveryHarness(dirname(__DIR__,2));$this->h->migrate();$this->h->seed();$this->service=new PasswordRecovery;}
    protected function tearDown(): void{$this->h->close();\Mockery::close();parent::tearDown();}
    private function issue(): string{return $this->service->issue('user1@example.test')[1];}
    private function rejected(callable $call): void{try{$call();$this->fail('Expected invalid code');}catch(ValidationException $e){$this->assertSame(['otp'=>[PasswordRecovery::INVALID]],$e->errors());}}

    public function test_code_is_hashed_and_preview_never_consumes_and_resend_replaces_it(): void
    {
        $code=$this->issue();$row=$this->h->connection()->table('password_reset_tokens')->first();
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/D',$code);$this->assertStringStartsWith('otp-v1:',$row->token);
        $this->assertTrue(Hash::check($code,substr($row->token,7)));$this->assertStringNotContainsString($code,$row->token);
        $this->assertTrue((new VerifyForgotPasswordOtpAction)->execute('user1@example.test',$code));
        $this->assertSame(1,$this->h->connection()->table('password_reset_tokens')->count());
        $new=$this->issue();$this->assertNotSame($row->token,$this->h->connection()->table('password_reset_tokens')->value('token'));
        if($new!==$code)$this->rejected(fn()=>$this->service->verify('user1@example.test',$code));
        $this->assertTrue($this->service->verify('user1@example.test',$new));
    }
    public function test_reset_atomically_revokes_only_this_users_tokens_sessions_and_remember_cookie(): void
    {
        $code=$this->issue();$old=\Laravel\Sanctum\PersonalAccessToken::findToken('token-1');$this->assertNotNull($old);
        (new ResetPasswordAction)->execute('user1@example.test',$code,'new-password');
        $user=$this->h->connection()->table('users')->where('id',1)->first();
        $this->assertTrue(Hash::check('new-password',$user->password));$this->assertNotSame('old-remember',$user->remember_token);
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::findToken('token-1'));
        $this->assertNotNull(\Laravel\Sanctum\PersonalAccessToken::findToken('token-2'));
        $this->assertSame([2],$this->h->connection()->table('sessions')->pluck('user_id')->all());
        $this->assertSame(0,$this->h->connection()->table('password_reset_tokens')->count());
        $this->rejected(fn()=>$this->service->reset('user1@example.test',$code,'attacker-password'));
        $this->assertTrue(Hash::check('new-password',$this->h->connection()->table('users')->where('id',1)->value('password')));
        $this->assertSame([['info','auth.password_recovery_completed',['user_id'=>1]]],$this->h->app['log']->records);
    }
    public function test_wrong_unknown_expired_and_legacy_codes_have_same_failure(): void
    {
        $code=$this->issue();$this->rejected(fn()=>$this->service->verify('user1@example.test','000000'));
        $this->rejected(fn()=>$this->service->verify('missing@example.test',$code));
        $this->h->connection()->table('password_reset_tokens')->update(['created_at'=>now()->subMinutes(15)]);
        $this->rejected(fn()=>$this->service->verify('user1@example.test',$code));
        $this->h->connection()->table('password_reset_tokens')->update(['created_at'=>now(),'token'=>$code]);
        $this->rejected(fn()=>$this->service->reset('user1@example.test',$code,'new-password'));
        $this->assertSame(2,$this->h->connection()->table('sessions')->count());
    }
    public function test_failed_database_cache_attempts_commit_across_ips_and_verify_reset_share_budget(): void
    {
        $code=$this->issue();
        for($i=0;$i<5;$i++){$this->h->ip('10.0.0.'.($i+1));$this->rejected(fn()=>$this->service->verify('user1@example.test','000000'));}
        $this->h->ip('10.0.1.1');$this->expectException(TooManyRequestsHttpException::class);
        $this->service->reset('user1@example.test',$code,'new-password');
    }
    public function test_resend_does_not_clear_guess_budget_and_send_is_limited_per_account(): void
    {
        for($i=0;$i<3;$i++){$this->h->ip('10.0.0.'.($i+1));$this->issue();}
        $this->h->ip('10.0.1.1');$this->expectException(TooManyRequestsHttpException::class);$this->issue();
    }
    public function test_revocation_failure_rolls_back_password_code_tokens_and_sessions(): void
    {
        $code=$this->issue();$this->h->connection()->statement("CREATE TRIGGER fail_revoke BEFORE DELETE ON sessions BEGIN SELECT RAISE(ABORT, 'fixture-delete-failure'); END");
        try{$this->service->reset('user1@example.test',$code,'new-password');$this->fail();}catch(\Illuminate\Database\QueryException $e){}
        $this->assertTrue(Hash::check('old-password',$this->h->connection()->table('users')->where('id',1)->value('password')));
        $this->assertSame(2,$this->h->connection()->table('personal_access_tokens')->count());$this->assertSame(2,$this->h->connection()->table('sessions')->count());
        $this->assertTrue($this->service->verify('user1@example.test',$code));$this->assertSame([],$this->h->app['log']->records);
    }
    public function test_unsupported_session_storage_fails_closed_without_partial_reset(): void
    {
        $code=$this->issue();$this->h->app['config']->set('session.driver','file');
        try{$this->service->reset('user1@example.test',$code,'new-password');$this->fail();}catch(\RuntimeException $e){$this->assertSame('Unsupported recovery session storage.',$e->getMessage());}
        $this->assertTrue(Hash::check('old-password',$this->h->connection()->table('users')->where('id',1)->value('password')));
        $this->assertSame(1,$this->h->connection()->table('password_reset_tokens')->count());
    }
    public function test_legacy_cleanup_never_restores_credentials_or_removes_new_codes(): void
    {
        $this->issue();$this->h->connection()->table('password_reset_tokens')->insert(['email'=>'old@example.test','token'=>'123456','created_at'=>now()]);
        $migration=require dirname(__DIR__,2).'/database/migrations/2026_12_02_000002_invalidate_legacy_recovery_codes.php';$migration->up();$migration->down();
        $this->assertSame(['user1@example.test'],$this->h->connection()->table('password_reset_tokens')->pluck('email')->all());
    }
    public function test_validation_does_not_query_user_existence_and_accepts_only_six_digits(): void
    {
        foreach([new ForgotPasswordRequest,new ResetPasswordRequest] as $request){$rules=$request->rules();$this->assertStringNotContainsString('exists:',$rules['email']);}
        $rules=(new ResetPasswordRequest)->rules();
        foreach(['123456','000001'] as $otp)$this->assertFalse($this->h->app['validator']->make(['email'=>'missing@example.test','otp'=>$otp,'password'=>'password123','password_confirmation'=>'password123'],$rules)->fails());
        foreach(['abcdef','12345','1234567'] as $otp)$this->assertTrue($this->h->app['validator']->make(['email'=>'missing@example.test','otp'=>$otp,'password'=>'password123','password_confirmation'=>'password123'],$rules)->fails());
    }
    public function test_guesses_do_not_cross_accounts_and_missing_or_future_timestamps_are_invalid(): void
    {
        $code=$this->issue();$this->rejected(fn()=>$this->service->reset('user2@example.test',$code,'new-password'));
        foreach([null,now()->addMinute()] as $date){
            $this->h->connection()->table('password_reset_tokens')->update(['created_at'=>$date]);
            $this->rejected(fn()=>$this->service->verify('user1@example.test',$code));
        }
        $this->assertSame(2,$this->h->connection()->table('personal_access_tokens')->count());
    }
    public function test_send_cannot_reset_the_guess_budget_and_throttle_expires(): void
    {
        $this->issue();
        for($i=0;$i<5;$i++)$this->rejected(fn()=>$this->service->verify('user1@example.test','000000'));
        $code=$this->issue();
        try{$this->service->verify('user1@example.test',$code);$this->fail();}catch(TooManyRequestsHttpException $e){$this->assertGreaterThan(0,(int)$e->getHeaders()['Retry-After']);}
        \Carbon\Carbon::setTestNow(now()->addSeconds(901));$new=$this->issue();$this->assertTrue($this->service->verify('user1@example.test',$new));
    }
    public function test_cache_outage_fails_closed_without_changing_password(): void
    {
        $code=$this->issue();$this->h->connection()->statement('DROP TABLE cache');
        try{$this->service->reset('user1@example.test',$code,'new-password');$this->fail();}catch(\Illuminate\Database\QueryException $e){}
        $this->assertSame(1,$this->h->connection()->table('password_reset_tokens')->count());
        $this->assertTrue(Hash::check('old-password',$this->h->connection()->table('users')->where('id',1)->value('password')));
    }
    public function test_issuer_sends_the_actual_hashed_code_using_active_company_mail_without_network(): void
    {
        $this->h->connection()->statement('CREATE TABLE mail_settings(id INTEGER PRIMARY KEY, company_id INTEGER, mail_host TEXT, deleted_at TEXT)');
        $this->h->connection()->table('users')->where('id',1)->update(['active_company_id'=>77]);
        $this->h->connection()->table('mail_settings')->insert([
            ['id'=>20,'company_id'=>77,'mail_host'=>'fixture-tenant.invalid','deleted_at'=>null],
            ['id'=>21,'company_id'=>88,'mail_host'=>'wrong-company.invalid','deleted_at'=>null],
        ]);
        $mailer=new class {
            public string $recipient='';public array $sent=[];
            public function to($email){$this->recipient=$email;return $this;}
            public function send($mail){$this->sent[]=$mail;}
        };
        $manager=\Mockery::mock(\Illuminate\Mail\MailManager::class);
        $manager->shouldReceive('purge')->once()->with('tenant_mailer_20');
        $manager->shouldReceive('mailer')->once()->with('tenant_mailer_20')->andReturn($mailer);
        \Illuminate\Support\Facades\Mail::swap($manager);
        (new SendForgotPasswordOtpAction)->execute('user1@example.test','https://frontend.example.test/forgot-password');
        $this->assertSame('user1@example.test',$mailer->recipient);$this->assertCount(1,$mailer->sent);
        $this->assertInstanceOf(\App\Mail\SendOtpMail::class,$mailer->sent[0]);
        $this->assertSame('fixture-tenant.invalid',config('mail.mailers.tenant_mailer_20.host'));
        $this->assertTrue(Hash::check($mailer->sent[0]->otp,substr($this->h->connection()->table('password_reset_tokens')->value('token'),7)));
        $this->assertSame(0,$this->h->connection()->transactionLevel());
        (new SendForgotPasswordOtpAction)->execute('missing@example.test');
        $this->assertCount(1,$mailer->sent);
    }
    public function test_controller_masks_delivery_errors_and_recovery_payloads_are_never_logged(): void
    {
        $controller=new AuthController;$request=ForgotPasswordRequest::create('/forgot-password','POST',['email'=>'missing@example.test']);
        $action=\Mockery::mock(SendForgotPasswordOtpAction::class);$action->shouldReceive('execute')->andReturnNull();
        $ok=$controller->forgotPassword($request,$action);
        $failed=\Mockery::mock(SendForgotPasswordOtpAction::class);$failed->shouldReceive('execute')->andThrow(new \RuntimeException('fixture-smtp-secret'));
        $this->assertSame($ok->getContent(),$controller->forgotPassword($request,$failed)->getContent());
        $reset=ResetPasswordRequest::create('/reset-password','POST',['email'=>'user1@example.test','otp'=>'000000','password'=>'new-password']);
        $response=$controller->resetPassword($reset,new ResetPasswordAction);
        $this->assertSame(422,$response->getStatusCode());$this->assertStringNotContainsString('000000',$response->getContent());
        $this->assertSame([],$this->h->app['log']->records);
    }
}
