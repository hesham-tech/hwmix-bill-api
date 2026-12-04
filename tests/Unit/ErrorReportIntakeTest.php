<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
use Illuminate\Http\UploadedFile;
use App\Models\ErrorReport;
use App\Support\ErrorReportPolicy;
use Illuminate\Support\Facades\Storage;
require_once dirname(__DIR__).'/Support/ErrorReportingHarness.php';
final class ErrorReportIntakeTest extends TestCase
{
    private \Tests\Support\ErrorReportingHarness $h;
    protected function setUp(): void{$this->h=new \Tests\Support\ErrorReportingHarness;}
    protected function tearDown(): void{$this->h->close();parent::tearDown();}
    private function reportCount(): int{return $this->h->db->getConnection()->table('error_reports')->count();}
    public function test_real_public_aliases_share_validation_and_store_only_allowlisted_metadata(): void
    {
        foreach(['/api/error-reports','/api/v1/error-reports'] as $path){
            $r=$this->h->call(['message'=>'Fixture token=synthetic-secret','url'=>'https://user:pass@example.test/path?otp=123456',
                'user_id'=>999,'company_id'=>999,'branch_id'=>999,'payload'=>json_encode(['timestamp'=>'2026-12-04','screen'=>['width'=>390,'height'=>844],
                    'username'=>'private-user','request'=>['method'=>'POST','url'=>'https://api.example.test/path?token=synthetic-secret','headers'=>['Authorization'=>'synthetic-secret'],'data'=>['password'=>'synthetic-secret']]])],$path);
            $this->assertSame(201,$r->getStatusCode());$body=json_decode($r->getContent(),true);$this->assertGreaterThan(0,$body['report_id']);
        }
        $this->assertSame(2,$this->reportCount());$row=$this->h->db->getConnection()->table('error_reports')->first();
        $this->assertNull($row->user_id);$this->assertNull($row->company_id);$this->assertNull($row->branch_id);
        $this->assertSame('https://example.test',$row->url);$this->assertStringNotContainsString('synthetic-secret',$row->message.$row->payload);
        $payload=json_decode($row->payload,true);$this->assertArrayNotHasKey('headers',$payload['request']);$this->assertArrayNotHasKey('username',$payload);
        $this->assertFalse(file_exists($this->h->temp.'/error.log'));
    }
    public function test_invalid_and_oversized_payloads_are_422_before_any_storage_or_log_body(): void
    {
        $deep=[];for($i=0;$i<8;$i++)$deep=['deep'=>$deep];
        $cases=[[],['message'=>str_repeat('x',2001)],['message'=>'Fixture','payload'=>'{bad'],['message'=>'Fixture','payload'=>$deep],
            ['message'=>'Fixture','payload'=>array_fill(0,101,1)],['message'=>'Fixture','payload'=>str_repeat('x',16385)],['message'=>'Fixture','severity'=>'unbounded']];
        foreach($cases as $i=>$case){$case['token']='synthetic-secret';$r=$this->h->call($case,server:['REMOTE_ADDR'=>'10.0.0.'.($i+1)]);$this->assertSame(422,$r->getStatusCode());}
        $this->assertSame(0,$this->reportCount());$this->assertStringNotContainsString('synthetic-secret',json_encode($this->h->logger->records));
        $this->assertFalse(file_exists($this->h->temp.'/error.log'));
    }
    public function test_body_413_and_shared_ip_throttle_429_prevent_new_writes(): void
    {
        $this->assertSame(413,$this->h->call(['message'=>'Fixture'],server:['CONTENT_LENGTH'=>ErrorReportPolicy::MAX_BODY+1])->getStatusCode());
        for($i=0;$i<5;$i++)$this->assertSame(201,$this->h->call(['message'=>'Fixture'],$i%2?'/api/error-reports':'/api/v1/error-reports')->getStatusCode());
        $r=$this->h->call(['message'=>'Fixture'],'/api/error-reports');$this->assertSame(429,$r->getStatusCode());$this->assertGreaterThan(0,(int)$r->headers->get('Retry-After'));
        $this->assertSame(5,$this->reportCount());
    }
    public function test_database_failure_is_503_without_null_id_or_exception_details(): void
    {
        $this->h->db->getConnection()->statement('DROP TABLE error_reports');$r=$this->h->call(['message'=>'Fixture synthetic-secret']);
        $this->assertSame(503,$r->getStatusCode());$data=json_decode($r->getContent(),true);
        $this->assertArrayNotHasKey('report_id',$data);$this->assertArrayNotHasKey('error',$data);$this->assertArrayNotHasKey('trace',$data);
        $this->assertStringNotContainsString('synthetic-secret',json_encode($this->h->logger->records));
    }
    public function test_private_screenshot_is_reencoded_and_only_root_can_download_it(): void
    {
        $r=$this->h->call(['message'=>'Fixture'],files:['screenshot'=>UploadedFile::fake()->image('untrusted-name.png',20,20)],authenticated:true);
        $this->assertSame(201,$r->getStatusCode());$id=json_decode($r->getContent(),true)['report_id'];$row=ErrorReport::find($id);
        $this->assertSame('/api/v1/error-reports/'.$id.'/screenshot',$row->screenshot_url);
        $path=\App\Services\ErrorReportScreenshot::path($row->getRawOriginal('screenshot_url'));
        $this->assertTrue(Storage::disk('local')->exists($path));$this->assertSame([],Storage::disk('public')->allFiles());
        $this->assertSame(7,$row->user_id);$this->assertSame(1,$row->company_id);$this->assertNull($row->branch_id);
        $this->assertSame(403,$this->h->call([],"/api/v1/error-reports/$id/screenshot",method:'GET')->getStatusCode());
        $this->h->user->permissions=[];$this->assertSame(403,$this->h->call([],"/api/v1/error-reports/$id/screenshot",authenticated:true,method:'GET')->getStatusCode());
        $this->h->user->permissions=['admin.super'];$image=$this->h->call([],"/api/v1/error-reports/$id/screenshot",authenticated:true,method:'GET');
        $this->assertSame(200,$image->getStatusCode());$this->assertSame('image/jpeg',$image->headers->get('Content-Type'));
        $this->assertSame('nosniff',$image->headers->get('X-Content-Type-Options'));
        ob_start();$image->sendContent();$bytes=ob_get_clean();$this->assertStringStartsWith("\xff\xd8",$bytes);$this->assertLessThanOrEqual(1048576,strlen($bytes));
    }
    public function test_legacy_or_traversal_screenshot_values_are_never_proxied(): void
    {
        $r=$this->h->call(['message'=>'Fixture']);$id=json_decode($r->getContent(),true)['report_id'];
        foreach(['https://evil.example.test/private','/storage/legacy.png','private:../../secret.jpg'] as $value){
            $this->h->db->getConnection()->table('error_reports')->where('id',$id)->update(['screenshot_url'=>$value]);
            $this->assertNull(ErrorReport::find($id)->screenshot_url);
            $this->assertSame(404,$this->h->call([],"/api/v1/error-reports/$id/screenshot",authenticated:true,method:'GET')->getStatusCode());
        }
    }
    public function test_database_failure_removes_the_owned_private_image(): void
    {
        $this->h->db->getConnection()->statement("CREATE TRIGGER fail_report BEFORE INSERT ON error_reports BEGIN SELECT RAISE(ABORT,'fixture-db-outage'); END");
        $r=$this->h->call(['message'=>'Fixture'],files:['screenshot'=>UploadedFile::fake()->image('fixture.jpg',20,20)]);
        $this->assertSame(503,$r->getStatusCode());$this->assertSame(0,$this->reportCount());$this->assertSame([],Storage::disk('local')->allFiles());
    }
    public function test_image_byte_type_and_pixel_limits_reject_before_writing(): void
    {
        $images=[UploadedFile::fake()->create('fake.png',1,'image/png'),UploadedFile::fake()->image('big.jpg',2000,1100),UploadedFile::fake()->image('large.png',20,20)->size(1025),[UploadedFile::fake()->image('one.png',20,20),UploadedFile::fake()->image('two.png',20,20)]];
        foreach($images as $i=>$image)$this->assertSame(422,$this->h->call(['message'=>'Fixture'],files:['screenshot'=>$image],server:['REMOTE_ADDR'=>'10.0.0.'.($i+1)])->getStatusCode());
        $this->assertSame(0,$this->reportCount());$this->assertSame([],Storage::disk('local')->allFiles());
    }
    public function test_log_failure_cannot_turn_a_committed_report_into_an_error(): void
    {
        $this->h->logger->fail=true;$r=$this->h->call(['message'=>'Fixture']);$this->assertSame(201,$r->getStatusCode());$this->assertSame(1,$this->reportCount());
    }
    public function test_partial_file_write_failure_is_compensated_without_accepting_report(): void
    {
        $real=Storage::disk('local');
        $disk=new class($real){
            public function __construct(private $real){}
            public function put($path,$bytes,$options){$this->real->put($path,$bytes,$options);return false;}
            public function delete($path){return $this->real->delete($path);}
            public function allFiles(){return $this->real->allFiles();}
        };
        Storage::swap(new class($disk){public function __construct(private $disk){}public function disk($name){return $this->disk;}});
        $r=$this->h->call(['message'=>'Fixture'],files:['screenshot'=>UploadedFile::fake()->image('fixture.png',20,20)]);
        $this->assertSame(503,$r->getStatusCode());$this->assertSame(0,$this->reportCount());$this->assertSame([],$real->allFiles());
    }
    public function test_hour_budget_cannot_be_bypassed_by_waiting_for_minute_budget(): void
    {
        for($window=0;$window<4;$window++){
            for($i=0;$i<5;$i++)$this->assertSame(201,$this->h->call(['message'=>'Fixture'])->getStatusCode());
            \Carbon\Carbon::setTestNow(now()->addSeconds(61));
        }
        $this->assertSame(429,$this->h->call(['message'=>'Fixture'],'/api/error-reports')->getStatusCode());$this->assertSame(20,$this->reportCount());
    }
    public function test_raw_body_limit_does_not_trust_the_declared_content_length(): void
    {
        $r=\Illuminate\Http\Request::create('/api/error-reports','POST',[],[],[],['CONTENT_TYPE'=>'application/json','CONTENT_LENGTH'=>1],str_repeat('x',ErrorReportPolicy::MAX_BODY+1));
        $this->h->request($r);$response=$this->h->router->dispatch($r);
        $this->assertSame(413,$response->getStatusCode());$this->assertSame(0,$this->reportCount());
    }
    public function test_actual_kernel_places_the_counter_before_handler_sql_transaction(): void
    {
        $app=require dirname(__DIR__,2).'/bootstrap/app.php';
        $app->instance('config',new \Illuminate\Config\Repository(['app'=>['debug'=>false,'env'=>'testing']]));
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();\Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $priority=$app->make(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewarePriority();
        $limit=array_search(\App\Http\Middleware\LimitErrorReports::class,$priority,true);$transaction=array_search(\App\Http\Middleware\IdempotencyMiddleware::class,$priority,true);
        $this->assertNotFalse($limit);$this->assertNotFalse($transaction);$this->assertLessThan($transaction,$limit);$this->assertFalse($app->isBooted());
    }
    public function test_rate_store_outage_fails_closed_before_database_write(): void
    {
        $limiter=\Mockery::mock(\Illuminate\Cache\RateLimiter::class);$limiter->shouldReceive('hit')->andThrow(new \RuntimeException('synthetic-secret'));
        $this->h->app->instance(\Illuminate\Cache\RateLimiter::class,$limiter);\Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
        $r=$this->h->call(['message'=>'Fixture']);$this->assertSame(503,$r->getStatusCode());$this->assertSame(0,$this->reportCount());
        $this->assertStringNotContainsString('synthetic-secret',json_encode($this->h->logger->records));
    }
}
