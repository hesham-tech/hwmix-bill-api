<?php
namespace Tests\Unit;
require_once dirname(__DIR__).'/Support/IdempotencyHarness.php';

use App\Services\RequestIdempotency;
use Illuminate\Support\Facades\{Cache,Facade};
use PHPUnit\Framework\TestCase;
use Tests\Support\IdempotencyHarness;

/** Independent PHP workers, shared real local SQLite file/FileStore; no production connection. */
final class RequestIdempotencyProcessTest extends TestCase
{
    private string $directory;
    private IdempotencyHarness $h;
    private array $workers=[];
    protected function setUp(): void
    {
        if(!function_exists('proc_open'))$this->markTestSkipped('Local proc_open is unavailable.');
        $this->directory=sys_get_temp_dir().DIRECTORY_SEPARATOR.'hwnix-idempotency-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory);mkdir($this->directory.'/cache');touch($this->directory.'/fixture.sqlite');
        $this->h=new IdempotencyHarness(dirname(__DIR__,2),$this->directory.'/fixture.sqlite',$this->directory.'/cache');$this->h->migrate();
    }
    private function worker(string $mode,string $name): int
    {
        $command=[PHP_BINARY,dirname(__DIR__).'/Fixtures/idempotency_worker.php',$this->directory.'/fixture.sqlite',$this->directory.'/cache',$mode,$this->directory.'/'.$name];
        $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__,2));
        $this->assertIsResource($process);fclose($pipes[0]);$this->workers[]=[$process,$pipes];return array_key_last($this->workers);
    }
    private function workerResult(int $index): array
    {
        [$process,$pipes]=$this->workers[$index];$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);unset($this->workers[$index]);
        $this->assertSame('',$error);return ['exit'=>$status,'data'=>$output===''?null:json_decode($output,true,512,JSON_THROW_ON_ERROR)];
    }
    private function waitFor(string $file): void
    {
        $deadline=microtime(true)+15;
        while(!is_file($this->directory.'/'.$file)){
            if(microtime(true)>$deadline)$this->fail('Local worker did not reach the fixture barrier.');usleep(10000);
        }
    }
    public function test_two_workers_use_one_handler_even_after_the_shared_cache_lease_expires(): void
    {
        $first=$this->worker('lease_hold','first');$this->waitFor('first');usleep(1300000);
        $row=$this->h->connection()->table('idempotency_requests')->first();
        $lock=Cache::store()->lock('idempotency:v3:'.$row->scope_hash.':lock',1);
        $this->assertTrue($lock->get(),'The first worker cache lease must really have expired.');$lock->release();
        $second=$this->worker('normal','second');$competing=$this->workerResult($second);
        $this->assertSame(409,$competing['data']['status']);$this->assertFileDoesNotExist($this->directory.'/second');
        file_put_contents($this->directory.'/first.release','release');$completed=$this->workerResult($first);
        $this->assertSame(201,$completed['data']['status']);$this->assertContains('idempotency.cache_lease_elapsed',$completed['data']['logs']);
        $this->assertSame(1,$this->h->effects());$this->assertSame(1,$this->h->connection()->table('idempotency_requests')->count());
    }
    public function test_hard_exit_after_commit_before_cache_write_recovers_the_exact_receipt(): void
    {
        $worker=$this->worker('after_commit_crash','crashed');$result=$this->workerResult($worker);$this->assertSame(23,$result['exit']);
        $this->assertSame(1,$this->h->effects());
        $retry=$this->worker('normal','retried');$result=$this->workerResult($retry);
        $this->assertSame(201,$result['data']['status']);$this->assertSame(['effect'=>1],$result['data']['body']);
        $this->assertFileDoesNotExist($this->directory.'/retried');$this->assertSame(1,$this->h->effects());
    }
    public function test_hard_exit_before_commit_rolls_back_sql_but_never_reopens_unknown_attempt(): void
    {
        $worker=$this->worker('before_commit_crash','crashed');$result=$this->workerResult($worker);$this->assertSame(24,$result['exit']);
        $this->assertSame(0,$this->h->effects());
        $retry=$this->worker('normal','retried');$result=$this->workerResult($retry);
        $this->assertSame(409,$result['data']['status']);$this->assertFileDoesNotExist($this->directory.'/retried');
        $this->assertSame(0,$this->h->effects());
    }
    public function test_simultaneous_workers_during_total_cache_outage_still_create_one_effect(): void
    {
        $one=$this->worker('no_cache_race','one');$two=$this->worker('no_cache_race','two');
        $this->waitFor('one.ready');$this->waitFor('two.ready');file_put_contents($this->directory.'/start.go','go');
        $first=$this->workerResult($one);$second=$this->workerResult($two);
        $this->assertContains($first['data']['status'],[201,409]);$this->assertContains($second['data']['status'],[201,409]);
        $this->assertSame(1,(int)is_file($this->directory.'/one')+(int)is_file($this->directory.'/two'));
        $this->assertSame(1,$this->h->effects());$this->assertSame(1,$this->h->connection()->table('idempotency_requests')->count());
    }

    protected function tearDown(): void
    {
        if(!isset($this->directory)){parent::tearDown();return;}
        // Release only this fixture's workers before closing its disposable database.
        file_put_contents($this->directory.'/start.go','go');
        foreach(['first','second','crashed','retried','one','two'] as $name)file_put_contents($this->directory.'/'.$name.'.release','release');
        foreach(array_keys($this->workers) as $index)$this->workerResult($index);
        $this->h->connection()->disconnect();Facade::clearResolvedInstances();Facade::setFacadeApplication(null);
        $resolved=realpath($this->directory);$parent=realpath(sys_get_temp_dir());
        if($resolved===false || !str_starts_with($resolved,$parent.DIRECTORY_SEPARATOR.'hwnix-idempotency-test-'))throw new \RuntimeException('Refuse fixture cleanup outside its verified temp directory.');
        $files=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($resolved,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
        foreach($files as $file){if($file->isDir() && !$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());}
        rmdir($resolved);parent::tearDown();
    }
}
