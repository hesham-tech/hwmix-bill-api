<?php

namespace Tests\Feature;

use App\Models\{Company, CompanySubscription, Plan, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Http, Queue};
use Modules\Store\Models\StoreOutbox;
use Modules\Store\Services\StoreOutboxProcessor;
use Modules\Inventory\Models\{Product, ProductVariant, Stock, Unit, UnitGroup, Warehouse};
use Modules\Store\Models\StoreSellerProfile;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// اختبارات طلبات توفير كميات إضافية للمنتجات بالمتجر وإرسال الإشعارات لبريد البائع
class StoreStockRequestTest extends TestCase
{
    use RefreshDatabase;

    private Company $seller;
    private Product $product;
    private ProductVariant $variant;
    private User $eligibleAdmin;
    private User $eligibleStaff;
    private User $unrelatedStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(realpath(base_path('Modules/Store/Services/StoreStockRequestService.php')), realpath((new \ReflectionClass(\Modules\Store\Services\StoreStockRequestService::class))->getFileName()));
        Http::preventStrayRequests();
        config(['queue.default'=>'sync']);

        $platform = Company::factory()->create();
        config(['app.master_company_id' => $platform->id]);

        $this->seller = Company::factory()->create([
            'name' => 'هونكس تك',
            'email' => 'seller-main@example.test',
        ]);

        $plan = Plan::create([
            'name' => 'Marketplace',
            'code' => 'marketplace-stock-req',
            'price' => 0,
            'currency' => 'EGP',
            'duration' => 1,
            'duration_unit' => 'months',
            'is_active' => true,
            'features' => [
                'flags' => ['store_publish' => true],
                'store_policy' => [
                    'funding_mode' => 'credit',
                    'credit_limit_minor' => 100000,
                    'commission_percent' => '10.00',
                ],
            ],
        ]);

        CompanySubscription::create([
            'company_id' => $this->seller->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        setPermissionsTeamId($this->seller->id);
        foreach (['admin.super', 'admin.company', 'store.vendor.orders.view', 'cashier.view'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $this->eligibleAdmin = User::factory()->create([
            'company_id' => $this->seller->id,
            'active_company_id' => $this->seller->id,
            'email' => 'admin-one@example.test',
            'full_name' => 'أحمد المدير',
        ]);
        $this->eligibleAdmin->companies()->attach($this->seller->id, ['status' => 'active', 'full_name_in_company' => 'أحمد المدير']);
        $this->eligibleAdmin->givePermissionTo('admin.company');

        $this->eligibleStaff = User::factory()->create([
            'company_id' => $this->seller->id,
            'active_company_id' => $this->seller->id,
            'email' => 'orders-staff@example.test',
            'full_name' => 'سارة الطلبات',
        ]);
        $this->eligibleStaff->companies()->attach($this->seller->id, ['status' => 'active', 'full_name_in_company' => 'سارة الطلبات']);
        $this->eligibleStaff->givePermissionTo('store.vendor.orders.view');

        // مستخدم غير مصرح له بإدارة طلبات المتجر، لا يجب أن يصله البريد
        $this->unrelatedStaff = User::factory()->create([
            'company_id' => $this->seller->id,
            'active_company_id' => $this->seller->id,
            'email' => 'cashier-only@example.test',
            'full_name' => 'كاشير عادي',
        ]);
        $this->unrelatedStaff->companies()->attach($this->seller->id, ['status' => 'active', 'full_name_in_company' => 'كاشير عادي']);
        $this->unrelatedStaff->givePermissionTo('cashier.view');

        $warehouse = Warehouse::factory()->create(['company_id' => $this->seller->id]);
        $group = UnitGroup::create(['name' => 'Count', 'type' => 'count', 'company_id' => $this->seller->id]);
        $unit = Unit::create([
            'unit_group_id' => $group->id,
            'name' => 'قطعة',
            'code' => 'piece-stock-req',
            'decimal_places' => 0,
            'is_active' => true,
            'company_id' => $this->seller->id,
        ]);

        $this->product = Product::factory()->create([
            'company_id' => $this->seller->id,
            'name' => 'صب عربية بلوتوث',
            'is_active_in_store' => true,
            'active' => true,
            'base_unit_id' => $unit->id,
        ]);

        $this->variant = ProductVariant::factory()->create([
            'company_id' => $this->seller->id,
            'product_id' => $this->product->id,
            'sku' => 'SUB-CAR-01',
            'base_unit_id' => $unit->id,
            'retail_price' => '400.00',
            'status' => 'active',
        ]);

        Stock::factory()->create([
            'company_id' => $this->seller->id,
            'variant_id' => $this->variant->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => 3,
            'reserved' => 0,
            'cost' => '250.00',
            'status' => 'available',
        ]);

        StoreSellerProfile::create([
            'company_id' => $this->seller->id,
            'warehouse_id' => $warehouse->id,
            'is_enabled' => true,
            'pickup_address' => [
                'recipient_name' => 'Seller',
                'phone' => '01012345678',
                'city' => 'Cairo',
                'governorate_code' => 'cairo',
                'street' => 'Pickup St',
            ],
        ]);
    }

    public function test_guest_visitor_can_submit_stock_request_and_notifies_all_eligible_vendor_emails(): void
    {
        $response = $this->postJson("/api/v1/store/products/{$this->product->id}/stock-request", [
            'variant_id' => $this->variant->id,
            'requested_quantity' => 15,
            'source' => 'product_page',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.requester_type', 'guest')
            ->assertJsonPath('data.requested_quantity', 15)
            ->assertJsonPath('data.available_stock', 3);

        app(StoreOutboxProcessor::class)->drain(20, 10);
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $messages = $transport->messages();
        $this->assertCount(3, $messages);

        $recipients = [];
        foreach ($messages as $sent) {
            $msg = $sent->getOriginalMessage();
            $recipients[] = $msg->getTo()[0]->getAddress();
            $html = $msg->getHtmlBody();
            $this->assertStringContainsString('زائر', $html);
            $this->assertStringContainsString('صب عربية بلوتوث', $html);
            $this->assertStringContainsString('SUB-CAR-01', $html);
            $this->assertStringContainsString('15 قطعة', $html);
            $this->assertStringContainsString('3 قطعة', $html);
        }

        sort($recipients);
        $this->assertSame([
            'admin-one@example.test',
            'orders-staff@example.test',
            'seller-main@example.test',
        ], $recipients);

        $this->assertDatabaseHas('store_notifications', [
            'company_id' => $this->seller->id,
            'user_id' => $this->eligibleAdmin->id,
            'type' => 'product_stock_request',
        ]);
        $this->assertDatabaseHas('store_notifications', [
            'company_id' => $this->seller->id,
            'user_id' => $this->eligibleStaff->id,
            'type' => 'product_stock_request',
        ]);
    }

    public function test_authenticated_customer_name_is_included_and_html_escaped(): void
    {
        $customer = User::factory()->create([
            'company_id' => $this->seller->id,
            'active_company_id' => $this->seller->id,
            'full_name' => 'محمد <b>علي</b>',
            'phone' => '01099887766',
            'email' => 'buyer@example.test',
        ]);

        $this->actingAs($customer, 'sanctum');

        $response = $this->postJson("/api/v1/store/products/{$this->product->id}/stock-request", [
            'variant_id' => $this->variant->id,
            'requested_quantity' => 25,
            'source' => 'cart',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.requester_type', 'customer')
            ->assertJsonPath('data.requested_quantity', 25);

        app(StoreOutboxProcessor::class)->drain(20, 10);
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(3, $messages);

        $firstHtml = $messages->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('محمد &lt;b&gt;علي&lt;/b&gt;', $firstHtml);
        $this->assertStringContainsString('01099887766', $firstHtml);
        $this->assertStringContainsString('buyer@example.test', $firstHtml);
        $this->assertStringContainsString('سلة التسوق', $firstHtml);
        $this->assertStringContainsString('25 قطعة', $firstHtml);
    }

    public function test_duplicate_stock_request_is_idempotent_and_invalid_inputs_are_rejected(): void
    {
        $payload = [
            'variant_id' => $this->variant->id,
            'requested_quantity' => 10,
            'source' => 'product_page',
        ];

        $this->postJson("/api/v1/store/products/{$this->product->id}/stock-request", $payload)->assertCreated();
        $this->postJson("/api/v1/store/products/{$this->product->id}/stock-request", $payload)->assertCreated();

        app(StoreOutboxProcessor::class)->drain(20, 10);
        // نفس الطلب خلال النافذة الزمنية لا يرسل إيميلات مكررة
        $this->assertCount(3, Mail::mailer('array')->getSymfonyTransport()->messages());

        // كمية غير صالحة
        $this->postJson("/api/v1/store/products/{$this->product->id}/stock-request", [
            'variant_id' => $this->variant->id,
            'requested_quantity' => 0,
        ])->assertUnprocessable();

        // خيار غير تابع للمنتج
        $this->postJson("/api/v1/store/products/{$this->product->id}/stock-request", [
            'variant_id' => 999999,
            'requested_quantity' => 5,
        ])->assertUnprocessable();

        // منتج غير موجود
        $this->postJson('/api/v1/store/products/999999/stock-request', [
            'requested_quantity' => 5,
        ])->assertNotFound();

        $this->assertSame(0, DB::table('store_outbox')->where('status', 'manual_review')->count());
    }
    private function submitShortage(int $quantity=15): \Illuminate\Testing\TestResponse {
        return $this->postJson('/api/v1/store/products/'.$this->product->id.'/stock-request',['variant_id'=>$this->variant->id,'requested_quantity'=>$quantity]);
    }
    private function fanout(): void {
        $id=$this->submitShortage()->assertCreated()->json('data.request_id');
        app(StoreOutboxProcessor::class)->processId($id);
    }
    private function addresses(): array {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn($m)=>$m->getOriginalMessage()->getTo()[0]->getAddress())->all();
    }
    public function test_sync_submission_persists_only_and_scheduler_delivers_later(): void {
        Queue::fake();$this->submitShortage()->assertCreated();Queue::assertNothingPushed();
        $this->assertSame([], $this->addresses());$this->assertDatabaseHas('store_outbox',['kind'=>'product.stock_request','status'=>'pending']);
        app(StoreOutboxProcessor::class)->drain(20,10);$this->assertCount(3,$this->addresses());
    }
    public function test_available_quantity_is_rejected_without_side_effects(): void {
        $this->submitShortage(1)->assertUnprocessable()->assertJsonValidationErrors('requested_quantity');
        $this->submitShortage(3)->assertUnprocessable();$this->assertDatabaseCount('store_outbox',0);$this->assertSame([],$this->addresses());
    }
    public function test_zero_stock_accepts_a_request_for_one(): void {
        Stock::where('variant_id',$this->variant->id)->update(['quantity'=>0]);
        $this->submitShortage(1)->assertCreated()->assertJsonPath('data.available_stock',0);
    }
    public function test_membership_revoked_after_fanout_receives_no_mail(): void {
        $this->fanout();$this->eligibleStaff->companies()->updateExistingPivot($this->seller->id,['status'=>'suspended']);
        app(StoreOutboxProcessor::class)->drain(20,10);$this->assertCount(2,$this->addresses());$this->assertNotContains($this->eligibleStaff->email,$this->addresses());
    }
    public function test_permission_revoked_after_fanout_receives_no_mail(): void {
        $this->fanout();$this->eligibleStaff->revokePermissionTo('store.vendor.orders.view');
        app(StoreOutboxProcessor::class)->drain(20,10);$this->assertCount(2,$this->addresses());$this->assertNotContains($this->eligibleStaff->email,$this->addresses());
    }
    public function test_current_member_email_is_used_instead_of_snapshot(): void {
        $this->fanout();$old=$this->eligibleStaff->email;$this->eligibleStaff->update(['email'=>'current-staff@example.test']);
        app(StoreOutboxProcessor::class)->drain(20,10);$this->assertContains('current-staff@example.test',$this->addresses());$this->assertNotContains($old,$this->addresses());
    }
    public function test_current_company_email_is_used_and_duplicates_are_removed(): void {
        $this->seller->update(['email'=>$this->eligibleAdmin->email]);$this->fanout();
        $this->seller->update(['email'=>'current-company@example.test']);app(StoreOutboxProcessor::class)->drain(20,10);
        $this->assertContains('current-company@example.test',$this->addresses());$this->assertCount(count(array_unique($this->addresses())),$this->addresses());
    }
    public function test_foreign_member_and_legacy_email_only_entries_do_not_receive_private_data(): void {
        $this->fanout();$entry=StoreOutbox::where('kind','product.stock_request_mail')->get()->first(fn($e)=>($e->payload['recipient_kind']??null)==='user');
        $foreign=User::factory()->create();$p=$entry->payload;$p['recipient_id']=$foreign->id;$entry->update(['payload'=>$p]);
        app(StoreOutboxProcessor::class)->processId($entry->id);$this->assertSame([],$this->addresses());
        unset($p['recipient_kind'],$p['recipient_id']);$p['email']='legacy@example.test';$entry->update(['status'=>'pending','payload'=>$p]);app(StoreOutboxProcessor::class)->processId($entry->id);$this->assertSame([],$this->addresses());
    }
    public function test_rolling_deduplication_survives_bucket_boundary_then_expires(): void {
        $start=now()->startOfHour()->addMinutes(4)->addSeconds(59);$this->travelTo($start);
        $a=$this->submitShortage()->assertCreated()->json('data.request_id');$this->travel(2)->seconds();
        $b=$this->submitShortage()->assertCreated()->json('data.request_id');$this->assertSame($a,$b);
        $this->travel(299)->seconds();$c=$this->submitShortage()->assertCreated()->json('data.request_id');$this->assertNotSame($a,$c);$this->travelBack();
    }
    public function test_reserved_stock_is_subtracted_before_shortage_decision(): void {
        Stock::where('variant_id',$this->variant->id)->update(['reserved'=>2]);$this->submitShortage(1)->assertUnprocessable();$this->submitShortage(2)->assertCreated()->assertJsonPath('data.available_stock',1);
    }
    public function test_requests_are_rate_limited_without_sending_in_sync_mode(): void {
        for($i=0;$i<10;$i++)$this->submitShortage(15+$i)->assertCreated();
        $this->submitShortage(30)->assertStatus(429);$this->assertSame([],$this->addresses());
    }

    public function test_async_mode_dispatches_only_new_parent_requests(): void {
        config(['queue.default'=>'database']);Queue::fake();
        $this->submitShortage()->assertCreated();$this->submitShortage()->assertCreated();
        Queue::assertPushed(\Modules\Store\Jobs\ProcessStoreOutboxEntry::class,1);$this->assertSame([],$this->addresses());
    }

    public function test_queue_dispatch_failure_keeps_the_durable_request_successful(): void {
        config(['queue.default'=>'database']);
        $dispatcher=\Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('local simulated broker outage'));
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class,$dispatcher);
        $this->submitShortage()->assertCreated();$this->assertDatabaseHas('store_outbox',['kind'=>'product.stock_request','status'=>'pending']);$this->assertSame([],$this->addresses());
    }
    public function test_member_changed_to_company_mailbox_does_not_receive_a_duplicate(): void {
        $this->fanout();$this->eligibleStaff->update(['email'=>$this->seller->email]);
        app(StoreOutboxProcessor::class)->drain(20,10);$this->assertCount(2,$this->addresses());$this->assertCount(2,array_unique($this->addresses()));
    }

}
