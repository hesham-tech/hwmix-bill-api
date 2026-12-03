<?php
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
use Modules\AiPlatform\Models\AiProviderAccount;
use Modules\AiPlatform\Engines\PromptEngine;
require_once dirname(__DIR__).'/Support/AiHardeningHarness.php';
final class AiHardeningTest extends TestCase
{
    private \Tests\Support\AiHardeningHarness $h;
    protected function setUp(): void{$this->h=new \Tests\Support\AiHardeningHarness;}
    protected function tearDown(): void{$this->h->close();parent::tearDown();}
    private function call($method,$path,$data=[]){return $this->h->call($method,$path,$data);}
    private function data($response){return $this->h->data($response);}
    private function prompt($key='fixture-new',$system=false){return $this->call('POST','prompts',['key'=>$key,'title'=>'Fixture title','description'=>'Fixture description','template'=>'Hello {{name}}','is_system'=>$system]);}

    public function test_all_account_responses_and_nested_provider_accounts_exclude_secrets(): void
    {
        $this->h->db->getConnection()->table('ai_provider_accounts')->where('id',1)->update(['api_key_encrypted'=>'fixture-sensitive-cipher','extra_headers'=>'{"X-Fixture":"fixture-sensitive-header"}','notes'=>'fixture-sensitive-note']);
        foreach([$this->call('GET','accounts'),$this->call('GET','providers'),$this->call('PATCH','accounts/1/toggle'),$this->call('PUT','accounts/1',['label'=>'Fixture updated'])] as $response){
            $this->assertSame(200,$response->getStatusCode());$body=$response->getContent();
            foreach(['api_key_encrypted','extra_headers','fixture-sensitive-cipher','fixture-sensitive-header','fixture-sensitive-note'] as $secret)$this->assertStringNotContainsString($secret,$body);
        }
        $response=$this->call('POST','accounts',['ai_provider_id'=>1,'label'=>'New','api_key_encrypted'=>'fixture-write-only']);
        $this->assertSame(201,$response->getStatusCode());$this->assertArrayHasKey('api_key_hint',$this->data($response));
        $this->assertStringNotContainsString('api_key_encrypted',$response->getContent());$this->assertStringNotContainsString('fixture-write-only',$response->getContent());
        $model=AiProviderAccount::find(1);$this->assertArrayNotHasKey('api_key_encrypted',$model->toArray());$this->assertArrayNotHasKey('extra_headers',$model->toArray());
    }
    public function test_legacy_urls_cannot_expose_embedded_credentials_in_serialization(): void
    {
        $db=$this->h->db->getConnection();$db->table('ai_provider_accounts')->where('id',1)->update(['custom_base_url'=>'https://user:legacy-sensitive-password@custom.example.test/?key=legacy-sensitive-key']);
        $db->table('ai_providers')->where('id',1)->update(['base_url'=>'https://user:legacy-sensitive-password@custom.example.test']);
        foreach(['accounts','providers'] as $path){$response=$this->call('GET',$path);$this->assertSame(200,$response->getStatusCode());$this->assertStringNotContainsString('legacy-sensitive',$response->getContent());}
        $account=collect($this->data($this->call('GET','accounts')))->firstWhere('id',1);$this->assertTrue($account['custom_base_url_blocked']);$this->assertNull($account['custom_base_url']);
    }
    public function test_prompt_round_trip_preserves_title_text_description_and_advances_versions(): void
    {
        $created=$this->prompt();$this->assertSame(201,$created->getStatusCode());$data=$this->data($created);$id=$data['id'];
        $this->assertSame('Fixture title',$data['title']);$this->assertSame('Fixture title',$data['label']);$this->assertSame('text',$data['type']);
        $this->assertSame('Hello {{name}}',$data['template']);$this->assertSame('Fixture description',$data['description']);$this->assertSame(1,(int)$data['version']);
        $updated=$this->call('PUT','prompts/'.$id,['title'=>'New title','template'=>'Welcome {{ name }}']);$this->assertSame(200,$updated->getStatusCode());
        $this->assertSame('New title',$this->data($updated)['title']);$this->assertSame(2,(int)$this->data($updated)['current_version']);
        $this->call('PUT','prompts/'.$id,['description'=>'New description']);
        $rows=$this->h->db->getConnection()->table('ai_prompt_versions')->where('ai_prompt_id',$id)->orderBy('version')->get();
        $this->assertCount(2,$rows);$this->assertFalse((bool)$rows[0]->is_active);$this->assertTrue((bool)$rows[1]->is_active);
        $this->assertSame('Welcome Tester',(new PromptEngine)->build('fixture-new',1,['name'=>'Tester']));
        $list=$this->data($this->call('GET','prompts'));$saved=collect($list)->firstWhere('id',$id);
        $this->assertArrayNotHasKey('versions',$saved);$this->assertArrayNotHasKey('current_arabic_version',$saved);
        $this->assertSame('Welcome {{ name }}',$saved['template']);$this->assertSame('New description',$saved['description']);
        $this->assertSame(200,$this->call('DELETE','prompts/'.$id)->getStatusCode());
        $this->assertSame(0,$this->h->db->getConnection()->table('ai_prompt_versions')->where('ai_prompt_id',$id)->count());
    }
    public function test_global_scope_and_tenant_ownership_are_preserved_for_prompt_writes(): void
    {
        $response=$this->prompt('global-fixture',true);$id=$this->data($response)['id'];$this->assertNull($this->data($response)['company_id']);
        $this->assertSame(404,$this->call('PUT','prompts/'.$id,['title'=>'Wrong scope'])->getStatusCode());
        $this->assertSame(200,$this->call('PUT','prompts/'.$id,['is_system'=>true,'title'=>'Global changed'])->getStatusCode());
        $this->assertSame(404,$this->call('PUT','prompts/2',['template'=>'Other company'])->getStatusCode());
        $this->h->permissions=['admin.company'];$this->assertSame(403,$this->prompt('not-admin')->getStatusCode());
    }
    public function test_version_write_failure_rolls_back_creation_and_existing_prompt_changes(): void
    {
        $id=$this->data($this->prompt())['id'];$db=$this->h->db->getConnection();
        $db->statement("CREATE TRIGGER fail_version BEFORE INSERT ON ai_prompt_versions BEGIN SELECT RAISE(ABORT,'fixture-failure'); END");
        foreach([fn()=>$this->prompt('must-not-exist'),fn()=>$this->call('PUT','prompts/'.$id,['title'=>'Must rollback','template'=>'Must rollback'])] as $operation){
            try{$operation();$this->fail('Expected fixture insert failure');}catch(\Illuminate\Database\QueryException $e){}
        }
        $this->assertFalse($db->table('ai_prompts')->where('key','must-not-exist')->exists());
        $row=$db->table('ai_prompts')->where('id',$id)->first();$this->assertSame('Fixture title',$row->label);$this->assertSame(1,(int)$row->current_version);
        $this->assertSame(1,$db->table('ai_prompt_versions')->where('ai_prompt_id',$id)->count());
        $this->assertSame(1,(int)$db->table('ai_prompt_versions')->where('ai_prompt_id',$id)->value('is_active'));
    }
    public function test_locale_and_variable_validation_use_actual_schema_and_contract(): void
    {
        $id=$this->data($this->prompt())['id'];$db=$this->h->db->getConnection();
        $db->table('ai_prompt_versions')->insert(['ai_prompt_id'=>$id,'company_id'=>1,'version'=>2,'locale'=>'en','template'=>'English {{name}}','is_active'=>true]);
        $db->table('ai_prompt_variables')->insert(['ai_prompt_id'=>$id,'name'=>'name','type'=>'string','is_required'=>true]);
        $engine=new PromptEngine;$this->assertInstanceOf(\Modules\AiPlatform\Contracts\Engines\PromptEngineInterface::class,$engine);
        $this->assertSame('English Tester',$engine->build('fixture-new',1,['name'=>'Tester'],'en'));
        $this->assertSame('Hello Tester',$engine->preview('fixture-new',1,['name'=>'Tester']));
        $this->assertSame(['name'],$engine->validate('fixture-new',1,[]));$this->assertSame([],$engine->validate('fixture-new',1,['name'=>'Tester']));
    }
    public function test_agent_name_and_system_prompt_survive_create_update_and_fetch(): void
    {
        $created=$this->call('POST','agents',['key'=>'fixture-agent','name'=>'Agent name','system_prompt'=>'Initial instructions']);
        $this->assertSame(201,$created->getStatusCode());$row=$this->data($created);$id=$row['id'];
        $this->assertSame('Agent name',$row['name']);$this->assertSame('Initial instructions',$row['system_prompt']);$this->assertSame(1,(int)$row['company_id']);
        $updated=$this->call('PUT','agents/'.$id,['name'=>'Updated name','system_prompt'=>'Saved instructions']);
        $this->assertSame('Updated name',$this->data($updated)['name']);$this->assertSame('Saved instructions',$this->data($updated)['system_prompt']);
        $fetched=collect($this->data($this->call('GET','agents')))->firstWhere('id',$id);$this->assertSame('Saved instructions',$fetched['system_prompt']);
        $this->assertSame(404,$this->call('PUT','agents/2',['system_prompt'=>'Wrong tenant'])->getStatusCode());
        $this->assertSame(200,$this->call('DELETE','agents/'.$id)->getStatusCode());
    }
    public function test_empty_template_and_version_overflow_fail_without_changing_content(): void
    {
        $id=$this->data($this->prompt())['id'];$this->assertSame(422,$this->call('PUT','prompts/'.$id,['template'=>null])->getStatusCode());
        $db=$this->h->db->getConnection();$db->table('ai_prompt_versions')->where('ai_prompt_id',$id)->update(['version'=>127]);
        $this->assertSame(422,$this->call('PUT','prompts/'.$id,['template'=>'Too many versions','title'=>'Must rollback'])->getStatusCode());
        $this->assertSame('Fixture title',$db->table('ai_prompts')->where('id',$id)->value('label'));
    }
    public function test_write_policy_rejects_unsafe_bases_and_provider_changes_without_dropping_key(): void
    {
        $db=$this->h->db->getConnection();$db->table('ai_providers')->where('id',1)->update(['key'=>'openai']);
        foreach(['http://localhost:11434','https://127.0.0.1','https://api.openai.com.evil.test/v1','https://user:password@api.openai.com/v1'] as $url){
            $this->assertSame(422,$this->call('POST','accounts',['ai_provider_id'=>1,'label'=>'Rejected','api_key_encrypted'=>'fixture-write-key','custom_base_url'=>$url])->getStatusCode());
        }
        $response=$this->call('PUT','accounts/1',['custom_base_url'=>'https://api.openai.com/v1']);$this->assertSame(200,$response->getStatusCode());
        $db->table('ai_providers')->insert(['id'=>2,'key'=>'groq','label'=>'Groq','type'=>'llm','driver_class'=>\Modules\AiPlatform\Drivers\GroqDriver::class]);
        $this->assertSame(422,$this->call('PUT','accounts/1',['ai_provider_id'=>2])->getStatusCode());
        $this->assertSame(422,$this->call('PUT','accounts/1',['ai_provider_id'=>2,'custom_base_url'=>null])->getStatusCode());
        $this->assertSame(200,$this->call('PUT','accounts/1',['ai_provider_id'=>2,'custom_base_url'=>null,'api_key_encrypted'=>'fixture-new-provider-key'])->getStatusCode());
        $db->table('ai_providers')->insert(['id'=>3,'key'=>'anthropic','label'=>'Unsupported','type'=>'llm','driver_class'=>\Modules\AiPlatform\Drivers\OpenAiDriver::class]);
        $this->assertSame(422,$this->call('POST','accounts',['ai_provider_id'=>3,'label'=>'Rejected','api_key_encrypted'=>'fixture-key'])->getStatusCode());
    }
    public function test_missing_migration_fails_closed_instead_of_silently_dropping_content(): void
    {
        $db=$this->h->db->getConnection();
        $db->getSchemaBuilder()->table('ai_agents',fn($table)=>$table->dropColumn('system_prompt'));
        $agent=$this->call('POST','agents',['key'=>'must-not-exist','name'=>'Fixture','system_prompt'=>'Must not disappear']);
        $this->assertSame(503,$agent->getStatusCode());$this->assertFalse($db->table('ai_agents')->where('key','must-not-exist')->exists());
        $this->assertSame(503,$this->call('PUT','agents/1',['system_prompt'=>'Must not disappear'])->getStatusCode());
        $db->getSchemaBuilder()->table('ai_prompts',fn($table)=>$table->dropColumn('description'));
        $this->assertSame(503,$this->prompt('must-not-exist')->getStatusCode());
        $this->assertFalse($db->table('ai_prompts')->where('key','must-not-exist')->exists());
    }
    public function test_additive_migration_is_repeatable_and_rollback_preserves_content(): void
    {
        $migration=require dirname(__DIR__,2).'/database/migrations/2026_12_03_000001_add_ai_admin_content_fields.php';$migration->up();
        $this->assertTrue($this->h->db->getConnection()->getSchemaBuilder()->hasColumn('ai_agents','system_prompt'));
        $this->expectException(\RuntimeException::class);$migration->down();
    }
}
