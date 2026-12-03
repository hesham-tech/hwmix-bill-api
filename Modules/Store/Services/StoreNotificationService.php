<?php
namespace Modules\Store\Services;
use App\Models\{Company,User};
use Illuminate\Support\Facades\DB;
use Modules\Notification\Services\{WorkflowProcessor,StoreWorkflowDelivery};
use Modules\Store\Models\{StoreOrder,StoreEmailVerification,StoreOutbox};
class StoreNotificationService {
    private function send(string $email,string $subject,string $html,string $key,?int $companyId=null,string $toName=''): void {
        app(WorkflowProcessor::class)->sendTransactionalEmail($companyId??(int)config('app.master_company_id',1),$email,$subject,$html,$key,$toName);
    }
    private function dashboard(string $key,string $type,string $title,string $message,?int $userId,?int $companyId,?int $orderId): void {
        DB::table('store_notifications')->insertOrIgnore(['deduplication_key'=>$key,'type'=>$type,'title'=>$title,'message'=>$message,
            'user_id'=>$userId,'company_id'=>$companyId,'store_order_id'=>$orderId,'created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
    }
    public function verification(array $payload): void {
        $verification=StoreEmailVerification::find($payload['verification_id']);
        if(!$verification||$verification->verified_at||$verification->expires_at->isPast()||!hash_equals($verification->token_hash,hash_hmac('sha256',$payload['code'],config('app.key'))))return;
        $user=User::withoutGlobalScopes()->find($verification->user_id);
        if(!$user||$user->email!==$verification->email)return;
        $this->send($verification->email,'رمز توثيق بريد المتجر','<p dir="rtl">رمز توثيق بريدك: <strong>'.e($payload['code']).'</strong>. تنتهي صلاحيته خلال 15 دقيقة.</p>','verification:'.$verification->id.':'.$verification->token_hash);
    }
    public function customer(StoreOutbox $entry): void {
        $p=$entry->payload;$order=StoreOrder::with('customer')->findOrFail($p['order_id']);$title='تحديث طلب المتجر '.$order->order_number;
        $master=(int)config('app.master_company_id',1);
        $this->dashboard($entry->deduplication_key.':admin',$p['event'],$title,'تحديث على طلب المتجر.',null,$master,$order->id);
        if(!$order->customer_user_id)return;
        $this->dashboard($entry->deduplication_key.':dashboard',$p['event'],$title,'راجع تفاصيل الطلب لمتابعة آخر تحديث.',$order->customer_user_id,null,$order->id);
        if(!$order->customer?->email_verified_at)return;
        $event=$p['event']==='placed'?'created':($p['event']==='refunded'?'refunded':'updated');
        $url=rtrim(config('store.frontend_url'),'/').'/store/order-confirmation/'.rawurlencode($order->order_number);
        $labels=['placed'=>'استلام الطلب','confirmed'=>'تأكيد الطلب','processing'=>'تجهيز الطلب','shipped'=>'تسليم الشحنة للناقل','delivered'=>'تسليم الطلب','partial_cancellation'=>'إلغاء جزء من الطلب','refunded'=>'تحديث الاسترداد'];
        $vars=['{order_number}'=>$order->order_number,'{order_total}'=>(string)$order->total_amount,'{currency}'=>$order->currency,
            '{customer_name}'=>$order->customer->full_name,'{order_url}'=>$url,'{event_name}'=>$labels[$p['event']]??'تحديث الطلب'];
        if(!app(StoreWorkflowDelivery::class)->queue('store.customer.'.$event,'customer',$order->customer_user_id,$master,$vars,$entry->deduplication_key))
            $this->send($order->customer->email,$title,'<p dir="rtl">يوجد تحديث على طلبك <strong>'.e($order->order_number).'</strong>. يمكنك متابعة التفاصيل من قسم طلباتي في المتجر.</p>',$entry->deduplication_key,$master);
    }
    public function vendor(StoreOutbox $entry): void {
        $p=$entry->payload;$company=Company::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($p['company_id']);
        $event=$p['event']??'order.created';$title=$event==='return_requested'?'طلب إرجاع منتج':($event==='order.created'?'طلب متجر جديد':'تحديث طلب المتجر');
        $members=app(StoreVendorRecipients::class)->members($company->id);
        if($members->isEmpty())$this->dashboard($entry->deduplication_key.':dashboard',$event,$title,'راجع طلبات المتجر لمتابعة التحديث.',null,$company->id,$p['order_id']);
        foreach($members as $member)$this->dashboard($entry->deduplication_key.':member:'.$member->id,$event,$title,'راجع طلبات شركتك لمتابعة التحديث.',$member->id,$company->id,$p['order_id']);
        foreach($members->filter(fn($m)=>filter_var($m->email,FILTER_VALIDATE_EMAIL))->unique(fn($m)=>mb_strtolower(trim($m->email))) as $member){
            if(mb_strtolower(trim($member->email))===mb_strtolower(trim((string)$company->email)))continue;
            app(StoreOutboxService::class)->enqueue('order.vendor_member_notification',$entry->deduplication_key.':mail-member:'.$member->id,
                ['company_id'=>$company->id,'user_id'=>$member->id,'order_id'=>$p['order_id'],'sub_order_id'=>$p['sub_order_id']??null,'title'=>$title]);
        }
        if(!$company->email)return;
        $order=StoreOrder::findOrFail($p['order_id']);$canonical=match($event){'order.created'=>'created','return_requested'=>'return_requested','return_to_origin'=>'return_to_origin',default=>'updated'};
        $vars=['{company_name}'=>$company->name,'{order_number}'=>$order->order_number,'{order_url}'=>rtrim(config('store.frontend_url'),'/').'/app/my-store','{event_name}'=>$title];
        if(!app(StoreWorkflowDelivery::class)->queue('store.vendor.'.$canonical,'vendor',$company->id,$company->id,$vars,$entry->deduplication_key))
            $this->send($company->email,$title,'<p dir="rtl">يوجد تحديث في متجر '.e($company->name).'. افتح لوحة طلبات المتجر لمتابعته.</p>',$entry->deduplication_key,$company->id);
    }
    public function vendorMember(StoreOutbox $entry): string {
        $p=$entry->payload;$user=User::withoutGlobalScopes()->find($p['user_id']);
        if(!$user||!app(StoreVendorRecipients::class)->eligible($user,(int)$p['company_id'])||!filter_var($user->email,FILTER_VALIDATE_EMAIL))return 'completed';
        $order=StoreOrder::find($p['order_id']);if(!$order||!$order->subOrders()->where('company_id',$p['company_id'])->exists())return 'completed';
        $this->send($user->email,$p['title'],'<p dir="rtl">يوجد تحديث لطلب شركتك. افتح قسم متجر شركتي لمتابعته.</p>',$entry->deduplication_key,(int)$p['company_id']);
        return 'completed';
    }

    public function stockRequest(StoreOutbox $entry): string {
        $p = $entry->payload;
        $company = Company::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail((int) $p['company_id']);
        $members = app(StoreVendorRecipients::class)->members($company->id);
        $requesterLabel = !empty($p['is_guest']) ? 'زائر' : ('العميل ' . ($p['customer_name'] ?? 'عميل مسجل'));
        $title = 'طلب توفير منتج: ' . ($p['product_name'] ?? 'منتج بالمتجر');
        $dashMsg = "طلب {$requesterLabel} توفير كمية (" . (int) ($p['requested_quantity'] ?? 1) . ") من المنتج \"{$p['product_name']}\" (المتوفر حالياً: " . (int) ($p['available_stock'] ?? 0) . ").";

        if ($members->isEmpty()) {
            $this->dashboard($entry->deduplication_key . ':dashboard', 'product_stock_request', $title, $dashMsg, null, $company->id, null);
        }
        foreach ($members as $member) {
            $this->dashboard($entry->deduplication_key . ':member:' . $member->id, 'product_stock_request', $title, $dashMsg, $member->id, $company->id, null);
        }

        $recipients = $this->collectVendorEmails($company, $members);
        $outbox = app(StoreOutboxService::class);
        foreach ($recipients as $normalizedEmail => $recipient) {
            $mailEntry = $outbox->enqueue(
                'product.stock_request_mail',
                $entry->deduplication_key . ':mail:' . sha1($normalizedEmail),
                array_merge($p, [
                    'recipient_kind' => $recipient['kind'],
                    'recipient_id' => $recipient['id'],
                    'company_name' => $company->name,
                ])
            );
            if (config('queue.default') !== 'sync') \Modules\Store\Jobs\ProcessStoreOutboxEntry::dispatch($mailEntry->id);
        }

        return 'completed';
    }

    public function stockRequestMail(StoreOutbox $entry): string {
        $p = $entry->payload;
        $company = Company::withoutGlobalScopes()->whereNull('deleted_at')->find((int) $p['company_id']);
        if (!$company) return 'completed';
        if (($p['recipient_kind'] ?? null) === 'company' && (int)($p['recipient_id'] ?? 0) === (int)$company->id) {
            $email = trim((string)$company->email);
            $p['recipient_name'] = $company->name;
        } elseif (($p['recipient_kind'] ?? null) === 'user') {
            $user = User::withoutGlobalScopes()->find((int)($p['recipient_id'] ?? 0));
            if (!$user || !app(StoreVendorRecipients::class)->eligible($user, $company->id)) return 'completed';
            $email = trim((string)$user->email);
            $p['recipient_name'] = $user->full_name ?: $user->nickname ?: $company->name;
            // A member changed to the company mailbox must not get a second copy.
            if (mb_strtolower($email) === mb_strtolower(trim((string)$company->email))) return 'completed';
        } else {
            // Legacy snapshot-only entries cannot establish current authorization safely.
            return 'completed';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return 'completed';
        $p['company_name'] = $company->name;
        $subject = 'طلب توفير منتج بالمتجر: ' . ($p['product_name'] ?? 'منتج');
        $html = $this->buildStockRequestEmailHtml($p);
        $this->send($email, $subject, $html, $entry->deduplication_key, (int) $p['company_id'], (string) ($p['recipient_name'] ?? ''));
        return 'completed';
    }

    private function collectVendorEmails(Company $company, $members): array {
        $emails = [];
        $push = function (?string $email, string $name, string $kind, int $id) use (&$emails) {
            $clean = trim((string) $email);
            if (!filter_var($clean, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            $key = mb_strtolower($clean);
            if (!isset($emails[$key])) {
                $emails[$key] = ['email' => $clean, 'name' => $name, 'kind' => $kind, 'id' => $id];
            }
        };
        $push($company->email, (string) $company->name, 'company', (int)$company->id);
        foreach ($members as $member) {
            $memberName = trim((string) ($member->full_name ?: $member->nickname ?: $company->name));
            $push($member->email, $memberName, 'user', (int)$member->id);
        }
        return $emails;
    }

    private function buildStockRequestEmailHtml(array $p): string {
        $isGuest = !empty($p['is_guest']);
        $requesterTitle = $isGuest ? 'زائر (غير مسجل)' : ('العميل: ' . ($p['customer_name'] ?? 'عميل مسجل'));
        $sourceLabel = ($p['source'] ?? 'product_page') === 'cart' ? 'سلة التسوق' : 'صفحة المنتج';
        $productUrl = rtrim((string) config('store.frontend_url'), '/') . '/store/product/' . (int) ($p['product_id'] ?? 0);
        $vendorOrdersUrl = rtrim((string) config('store.frontend_url'), '/') . '/app/my-store';

        $rows = [
            ['label' => 'مقدم الطلب', 'value' => $requesterTitle],
            ['label' => 'المنتج', 'value' => (string) ($p['product_name'] ?? '-')],
        ];
        if (!empty($p['variant_name'])) {
            $rows[] = ['label' => 'الخيار', 'value' => (string) $p['variant_name']];
        }
        if (!empty($p['sku'])) {
            $rows[] = ['label' => 'رمز المنتج (SKU)', 'value' => (string) $p['sku']];
        }
        $unitSuffix = !empty($p['unit_name']) ? (' ' . $p['unit_name']) : '';
        $rows[] = ['label' => 'الكمية المطلوبة', 'value' => ((int) ($p['requested_quantity'] ?? 1)) . $unitSuffix];
        $rows[] = ['label' => 'الكمية المتوفرة حالياً', 'value' => ((int) ($p['available_stock'] ?? 0)) . $unitSuffix];
        if (isset($p['price'])) {
            $rows[] = ['label' => 'السعر الحالي', 'value' => number_format((float) $p['price'], 2) . ' ج.م'];
        }
        if (!$isGuest && !empty($p['customer_phone'])) {
            $rows[] = ['label' => 'هاتف العميل', 'value' => (string) $p['customer_phone']];
        }
        if (!$isGuest && !empty($p['customer_email'])) {
            $rows[] = ['label' => 'بريد العميل', 'value' => (string) $p['customer_email']];
        }
        $rows[] = ['label' => 'مكان الطلب', 'value' => $sourceLabel];
        if (!empty($p['requested_at'])) {
            $rows[] = ['label' => 'وقت الطلب', 'value' => (string) $p['requested_at']];
        }

        $tableRows = '';
        foreach ($rows as $row) {
            $tableRows .= '<tr>'
                . '<td style="padding:10px 12px;border-bottom:1px solid #e2e8f0;color:#475569;font-weight:bold;width:38%;">' . e($row['label']) . '</td>'
                . '<td style="padding:10px 12px;border-bottom:1px solid #e2e8f0;color:#0f172a;">' . e($row['value']) . '</td>'
                . '</tr>';
        }

        return '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;background:#f8fafc;padding:24px;color:#0f172a;">'
            . '<div style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;">'
            . '<div style="background:#1a73e8;color:#ffffff;padding:18px 24px;">'
            . '<h2 style="margin:0;font-size:18px;">طلب توفير كمية إضافية من منتج</h2>'
            . '<p style="margin:6px 0 0;font-size:13px;opacity:0.9;">متجر ' . e((string) ($p['company_name'] ?? 'HWNix')) . '</p>'
            . '</div>'
            . '<div style="padding:20px 24px;">'
            . '<p style="margin:0 0 16px;font-size:14px;line-height:1.7;">مرحباً، يرغب <strong>' . e($requesterTitle) . '</strong> في توفير كمية أكبر من المنتج التالي عبر المتجر الإلكتروني:</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;background:#ffffff;">' . $tableRows . '</table>'
            . '<div style="margin-top:20px;text-align:center;">'
            . '<a href="' . e($productUrl) . '" style="display:inline-block;background:#1a73e8;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:bold;margin:4px;">عرض المنتج بالمتجر</a>'
            . '<a href="' . e($vendorOrdersUrl) . '" style="display:inline-block;background:#f1f5f9;color:#0f172a;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:bold;margin:4px;">لوحة متجر شركتي</a>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }
}
