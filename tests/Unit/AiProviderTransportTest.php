<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
use Illuminate\Support\Facades\Http;
use Modules\AiPlatform\Services\Security\{ProviderDnsResolver,ProviderHttp};
use Modules\AiPlatform\Drivers\{OpenAiDriver,GroqDriver,GeminiDriver};
require_once dirname(__DIR__).'/Support/AiHardeningHarness.php';
final class AiProviderTransportTest extends TestCase
{
    private \Tests\Support\AiHardeningHarness $h;
    private object $dns;
    protected function setUp(): void
    {
        $this->h=new \Tests\Support\AiHardeningHarness;
        $this->dns=new class extends ProviderDnsResolver{public array $ips=['8.8.8.8'];public array $hosts=[];public function addresses(string $host): array{$this->hosts[]=$host;return $this->ips;}};
        $this->h->app->instance(ProviderDnsResolver::class,$this->dns);
        $this->h->app->instance('log',new \Psr\Log\NullLogger);
        Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
    }
    protected function tearDown(): void{$this->h->close();parent::tearDown();}
    public function test_urls_are_exact_provider_specific_https_bases(): void
    {
        foreach(ProviderHttp::BASES as $key=>$url){$this->assertSame($url,ProviderHttp::base($key));$this->assertSame($url,ProviderHttp::base($key,$url.'/'));}
        foreach(['http://api.openai.com/v1','https://api.openai.com:443/v1','https://user:pass@api.openai.com/v1','https://api.openai.com.evil.test/v1','https://127.0.0.1/v1','https://2130706433/v1','https://[::1]/v1','https://api.openai.com/v1?x=1','https://api.openai.com/v1#x','https://api.openai.com/%76%31','https://api.groq.com/openai/v1'] as $url){
            try{ProviderHttp::base('openai',$url);$this->fail($url);}catch(\InvalidArgumentException $e){$this->assertSame('AI destination is not approved.',$e->getMessage());}
        }
        Http::assertNothingSent();$this->assertSame([],$this->dns->hosts);
    }
    public function test_provider_identity_and_driver_must_match_before_using_the_key(): void
    {
        $provider=new \Modules\AiPlatform\Models\AiProvider(['key'=>'openai','driver_class'=>OpenAiDriver::class,'base_url'=>'https://api.openai.com/v1']);
        $account=new \Modules\AiPlatform\Models\AiProviderAccount(['custom_base_url'=>null]);$account->setRelation('provider',$provider);
        $this->assertSame('https://api.openai.com/v1',ProviderHttp::accountBase($account,new OpenAiDriver));
        foreach([new GroqDriver,new GeminiDriver] as $driver){try{ProviderHttp::accountBase($account,$driver);$this->fail();}catch(\InvalidArgumentException $e){$this->assertSame('AI provider and driver do not match.',$e->getMessage());}}
        $provider->key='anthropic';try{ProviderHttp::accountBase($account,new OpenAiDriver);$this->fail();}catch(\InvalidArgumentException $e){$this->assertSame('AI provider and driver are not approved.',$e->getMessage());}
        Http::assertNothingSent();
    }
    public function test_private_reserved_and_transitional_addresses_are_rejected(): void
    {
        foreach(['168.63.129.16','127.0.0.1','10.0.0.1','172.16.0.1','192.168.0.1','169.254.169.254','100.64.0.1','0.0.0.0','192.0.2.1','198.18.0.1','224.0.0.1','::1','::ffff:127.0.0.1','::ffff:8.8.8.8','fc00::1','fe80::1','2001:db8::1','2002:7f00:1::','bad-value'] as $ip)$this->assertFalse(ProviderHttp::publicAddress($ip),$ip);
        foreach(['8.8.8.8','1.1.1.1','2606:4700:4700::1111'] as $ip)$this->assertTrue(ProviderHttp::publicAddress($ip),$ip);
    }
    public function test_all_dns_answers_are_checked_and_empty_or_mixed_dns_fails_before_http(): void
    {
        foreach([[],['8.8.8.8','127.0.0.1'],['8.8.8.8','::ffff:169.254.169.254']] as $ips){
            $this->dns->ips=$ips;
            try{(new ProviderHttp)->client('openai');$this->fail('Expected DNS rejection');}catch(\RuntimeException $e){$this->assertStringStartsWith('AI destination',$e->getMessage());}
        }
        Http::assertNothingSent();
    }
    public function test_pinned_transport_disables_proxy_and_redirects_and_preserves_tls_hostname(): void
    {
        $options=null;
        Http::fake(function($request,$opts)use(&$options){$options=$opts;return Http::response([],302,['Location'=>'http://169.254.169.254/']);});
        $this->assertFalse((new OpenAiDriver)->healthCheck('synthetic-fixture-key'));
        Http::assertSentCount(1);
        $this->assertFalse($options['allow_redirects']);$this->assertSame('',$options['proxy']);$this->assertTrue($options['verify']);
        $this->assertSame(['api.openai.com:443:8.8.8.8'],$options['curl'][CURLOPT_RESOLVE]);$this->assertSame('',$options['curl'][CURLOPT_PROXY]);
        $this->assertSame(5,$options['connect_timeout']);$this->assertSame(30,$options['timeout']);
        Http::assertSent(fn($r)=>$r->url()==='https://api.openai.com/v1/models'&&$r->hasHeader('Authorization','Bearer synthetic-fixture-key'));
    }
    public function test_execute_stream_and_health_for_all_drivers_use_guarded_transport(): void
    {
        $requests=[];
        Http::fake(function($request,$options)use(&$requests){$requests[]=[$request,$options];return Http::response(['choices'=>[['message'=>['content'=>'Fixture answer']]],'candidates'=>[['content'=>['parts'=>[['text'=>'Fixture answer']]]]]],200);});
        foreach([new OpenAiDriver,new GroqDriver,new GeminiDriver] as $driver){
            $this->assertTrue($driver->execute('Fixture prompt',[], 'synthetic-fixture-key')->successful,$driver->getName());
            $chunks=iterator_to_array($driver->stream('Fixture prompt',[],'synthetic-fixture-key'));$this->assertNotEmpty($chunks);
            $this->assertTrue($driver->healthCheck('synthetic-fixture-key'));
        }
        $this->assertCount(9,$requests);
        foreach($requests as [$request,$options]){
            $this->assertStringNotContainsString('synthetic-fixture-key',$request->url());$this->assertFalse($options['allow_redirects']);
            $this->assertCount(1,$options['curl'][CURLOPT_RESOLVE]);
            if(str_contains($request->url(),'googleapis'))$this->assertTrue($request->hasHeader('x-goog-api-key','synthetic-fixture-key'));
        }
    }
    public function test_stored_unsafe_base_is_rechecked_for_each_entry_point_without_http(): void
    {
        foreach([new OpenAiDriver,new GroqDriver,new GeminiDriver] as $driver){
            foreach([fn()=>$driver->execute('Fixture',[],'synthetic-fixture-key','http://localhost'),fn()=>iterator_to_array($driver->stream('Fixture',[],'synthetic-fixture-key','http://localhost')),fn()=>$driver->healthCheck('synthetic-fixture-key','http://localhost')] as $operation){
                try{$result=$operation();$this->assertFalse(is_bool($result) ? $result : $result->successful);}catch(\InvalidArgumentException $e){$this->assertSame('AI destination is not approved.',$e->getMessage());}catch(\RuntimeException $e){$this->assertSame('AI provider stream failed.',$e->getMessage());}
            }
        }
        Http::assertNothingSent();
    }
    public function test_provider_error_or_connection_exception_cannot_echo_credentials(): void
    {
        $log=new class extends \Psr\Log\AbstractLogger{public array $records=[];public function log($level,string|\Stringable $message,array $context=[]): void{$this->records[]=[(string)$message,$context];}};
        $this->h->app->instance('log',$log);\Illuminate\Support\Facades\Log::clearResolvedInstance('log');
        foreach([false,true] as $exception){
            Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();
            Http::fake(function()use($exception){if($exception)throw new \Illuminate\Http\Client\ConnectionException('synthetic-fixture-key');return Http::response(['error'=>['message'=>'synthetic-fixture-key']],401);});
            foreach([new OpenAiDriver,new GroqDriver,new GeminiDriver] as $driver){$result=$driver->execute('Fixture',[],'synthetic-fixture-key');$this->assertFalse(is_bool($result) ? $result : $result->successful);$this->assertStringNotContainsString('synthetic-fixture-key',(string)$result->errorMessage);}
        }
        foreach([new OpenAiDriver,new GroqDriver,new GeminiDriver] as $driver){
            $this->assertFalse($driver->healthCheck('synthetic-fixture-key'));
            try{iterator_to_array($driver->stream('Fixture',[],'synthetic-fixture-key'));$this->fail('Expected stream failure');}catch(\RuntimeException $e){$this->assertSame('AI provider stream failed.',$e->getMessage());$this->assertNull($e->getPrevious());}
        }
        $this->assertStringNotContainsString('synthetic-fixture-key',json_encode($log->records));
    }
}
