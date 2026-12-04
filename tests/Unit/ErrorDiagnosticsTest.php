<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use App\Support\{SensitiveData,SafeDiagnostics};
require_once dirname(__DIR__).'/Support/ErrorReportingHarness.php';
final class ErrorDiagnosticsTest extends TestCase
{
    private \Tests\Support\ErrorReportingHarness $h;
    protected function setUp(): void{$this->h=new \Tests\Support\ErrorReportingHarness;}
    protected function tearDown(): void{$this->h->close();parent::tearDown();}
    public function test_metadata_excludes_payload_headers_query_messages_and_exception_arguments(): void
    {
        $r=Request::create('/api/users/synthetic-secret?token=synthetic-secret','POST',['nested'=>['password'=>'synthetic-secret'],'otp'=>'123456']);
        $r->headers->set('Authorization','Bearer synthetic-secret');$r->headers->set('X-Request-ID','synthetic-secret');
        $r->setRouteResolver(fn()=>new Route('POST','api/users/{user}',fn()=>null));$this->h->request($r);
        $response=api_error('token=synthetic-secret',['api_key'=>'synthetic-secret'],422);
        $data=json_decode($response->getContent(),true);$this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/D',$data['request_id']);
        $this->assertSame($data['request_id'],SafeDiagnostics::id($r));
        $this->assertSame('api/users/{user}',$this->h->logger->records[0][2]['route']);
        $this->assertStringNotContainsString('synthetic-secret',json_encode($this->h->logger->records));
        $this->assertStringNotContainsString('synthetic-secret',$response->getContent());
        $this->assertArrayNotHasKey('payload',$this->h->logger->records[0][2]);
    }
    public function test_debug_cannot_expose_sql_bindings_or_stack_and_logger_cannot_break_response(): void
    {
        $e=new \Illuminate\Database\QueryException('default','select * from private where password = ?', ['synthetic-secret'],new \PDOException('synthetic-secret'));
        $response=api_exception($e);$data=json_decode($response->getContent(),true);
        $this->assertSame(500,$response->getStatusCode());
        foreach(['error','exception','file','line','trace'] as $field)$this->assertArrayNotHasKey($field,$data);
        $this->assertStringNotContainsString('synthetic-secret',$response->getContent());
        $this->assertStringNotContainsString('synthetic-secret',json_encode($this->h->logger->records));
        $this->assertLessThan(1200,strlen(json_encode($this->h->logger->records)));
        $this->h->logger->fail=true;$this->assertSame(400,api_error('خطأ مفهوم')->getStatusCode());
        $this->assertSame(500,api_exception(new \RuntimeException('synthetic-secret'))->getStatusCode());
        $generic=api_error('synthetic-secret',['private_data'=>'synthetic-secret'],500);$this->assertSame(500,$generic->getStatusCode());$this->assertStringNotContainsString('synthetic-secret',$generic->getContent());
    }
    public function test_status_and_validation_array_contracts_are_kept_without_raw_errors(): void
    {
        $r=api_exception(ValidationException::withMessages(['password'=>'يجب أن تكون كلمة المرور أطول.']));
        $this->assertSame(422,$r->getStatusCode());$data=json_decode($r->getContent(),true);
        $this->assertIsArray($data['errors']['password']);
        $this->assertSame(403,api_exception(new \Illuminate\Auth\Access\AuthorizationException('synthetic-secret'))->getStatusCode());
        $notFound=(new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(\App\Models\User::class,['synthetic-secret']);
        $this->assertSame(404,api_exception($notFound)->getStatusCode());
        $limited=api_exception(new \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException(30,'synthetic-secret'));
        $this->assertSame(429,$limited->getStatusCode());$this->assertSame('30',$limited->headers->get('Retry-After'));
        $this->assertStringNotContainsString('synthetic-secret',json_encode($this->h->logger->records));
    }
    public function test_structural_redaction_is_bounded_and_free_text_patterns_are_cleaned(): void
    {
        $data=SensitiveData::redact(['headers'=>['Authorization'=>'Bearer synthetic-secret'],'nested'=>['api_key'=>'synthetic-secret','otp'=>'123456']]);
        $this->assertSame('[REDACTED]',$data['headers']['Authorization']);$this->assertSame('[REDACTED]',$data['nested']['otp']);
        $text=SensitiveData::text('Bearer synthetic-secret token=synthetic-secret https://user:synthetic-secret@example.test/path?key=synthetic-secret contact user@example.test');
        $this->assertStringNotContainsString('synthetic-secret',$text);$this->assertStringNotContainsString('user@example.test',$text);
        $this->assertSame('https://example.test',SensitiveData::url('https://user:pass@example.test/path?otp=123456#secret'));
        $this->assertLessThanOrEqual(255,strlen(SensitiveData::url('https://'.str_repeat('a',253).':8443/path')));
        $deep=[];for($i=0;$i<100;$i++)$deep=['next'=>$deep];$this->assertLessThan(300,strlen(json_encode(SensitiveData::redact($deep))));
        $this->assertLessThan(2000,strlen(json_encode(SensitiveData::redact(array_fill(0,1000,'value')))));
    }
}
