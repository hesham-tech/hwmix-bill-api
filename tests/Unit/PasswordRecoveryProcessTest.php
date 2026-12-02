<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
require_once dirname(__DIR__).'/Support/PasswordRecoveryHarness.php';
final class PasswordRecoveryProcessTest extends TestCase
{
    public function test_two_real_workers_cannot_successfully_reset_with_the_same_code(): void
    {
        $directory=sys_get_temp_dir().'/hwnix-recovery-test-'.bin2hex(random_bytes(8));mkdir($directory);
        $database=$directory.'/fixture.sqlite';touch($database);$workers=[];
        $h=new \Tests\Support\PasswordRecoveryHarness(dirname(__DIR__,2),$database);
        try{
            $h->migrate();$h->seed();$code=(new \App\Services\PasswordRecovery)->issue('user1@example.test')[1];
            for($i=0;$i<2;$i++){
                $pipes=[];$process=proc_open([PHP_BINARY,dirname(__DIR__).'/Fixtures/password_recovery_worker.php',$database,$code,$directory.'/'.$i.'.ready',$directory.'/'.(1-$i).'.ready'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                $this->assertIsResource($process);fclose($pipes[0]);$workers[]=[$process,$pipes];
            }
            $out=[];
            foreach($workers as [$process,$pipes]){
                $out[]=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
                $this->assertSame(0,proc_close($process),$error);
            }
            $workers=[];
            $this->assertSame(1,count(array_filter($out,fn($value)=>$value==='completed')),json_encode($out));
            $this->assertTrue(in_array('consumed',$out,true)||in_array('database-contention',$out,true));
            $this->assertSame(0,$h->connection()->table('password_reset_tokens')->count());
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('new-password',$h->connection()->table('users')->where('id',1)->value('password')));
            $this->assertSame([2],$h->connection()->table('sessions')->pluck('user_id')->all());
            $this->assertSame([2],$h->connection()->table('personal_access_tokens')->pluck('tokenable_id')->all());
        }finally{
            foreach($workers as [$process,$pipes]){if(is_resource($process))proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process))proc_close($process);}
            $h->close();
            $resolved=realpath($directory);$parent=realpath(sys_get_temp_dir());
            if($resolved && $parent && dirname($resolved)===$parent && str_starts_with(basename($resolved),'hwnix-recovery-test-')){
                foreach(glob($resolved.'/*') as $file)if(is_file($file)&&!is_link($file))unlink($file);
                rmdir($resolved);
            }
        }
    }
}
