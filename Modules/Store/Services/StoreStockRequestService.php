<?php

namespace Modules\Store\Services;

use App\Models\User;
use Illuminate\Support\Facades\{DB,Log};
use Illuminate\Support\Str;
use Modules\Inventory\Models\Product;
use Modules\Store\Models\StoreOutbox;
use Illuminate\Validation\ValidationException;
use Modules\Store\Jobs\ProcessStoreOutboxEntry;
use Modules\Store\Transformers\StoreProductResource;

// يعالج طلبات العملاء والزوار لتوفير كميات إضافية من منتجات المتجر ويجدول إشعار البائع
class StoreStockRequestService
{
    public function __construct(
        private StoreProductQueryService $products,
        private StoreOutboxService $outbox,
    ) {}

    public function submit(int $productId, array $data, ?User $customer, ?string $ipAddress = null): array
    {
        $product = $this->products->getProductById($productId);
        if (!$product) {
            abort(404, 'المنتج غير موجود أو غير متاح حالياً.');
        }

        $resolved = (new StoreProductResource($product))->resolve(request());
        $variants = collect($resolved['variants'] ?? []);
        $requestedVariantId = isset($data['variant_id']) ? (int) $data['variant_id'] : null;

        $variant = $requestedVariantId
            ? $variants->firstWhere('id', $requestedVariantId)
            : ($variants->firstWhere('id', $resolved['default_variant_id'] ?? null) ?? $variants->first());

        if ($requestedVariantId && !$variant) {
            throw ValidationException::withMessages([
                'variant_id' => 'خيار المنتج المحدد غير متاح لهذا المنتج.',
            ]);
        }

        $requestedQty = (int) $data['requested_quantity'];
        $availableStock = (int) ($variant['available_stock'] ?? $resolved['quantity'] ?? 0);
        $variantId = (int) ($variant['id'] ?? $product->id);
        if ($requestedQty <= $availableStock) {
            throw ValidationException::withMessages(['requested_quantity' => 'الكمية المطلوبة متوفرة حاليًا. يمكنك إضافتها للسلة دون طلب توفير.']);
        }

        $isGuest = $customer === null;
        $customerName = $isGuest
            ? 'زائر'
            : trim((string) ($customer->full_name ?: $customer->nickname ?: $customer->name ?: 'عميل مسجل'));

        $requesterKey = $isGuest
            ? 'guest:' . hash('sha256', (string) ($ipAddress ?: 'anonymous'))
            : 'user:' . $customer->id;
        $dedupPrefix = 'stock-request:' . hash('sha256', implode(':', [
            $product->company_id,
            $product->id,
            $variantId,
            $requestedQty,
            $requesterKey,
        ])) . ':';

        $payload = [
            'company_id' => (int) $product->company_id,
            'product_id' => (int) $product->id,
            'product_name' => (string) $product->name,
            'variant_id' => $variant ? (int) $variant['id'] : null,
            'variant_name' => $variant['name'] ?? null,
            'sku' => $variant['sku'] ?? $product->sku ?? null,
            'unit_name' => $variant['unit_name'] ?? ($resolved['unit']['name'] ?? null),
            'price' => (float) ($variant['price'] ?? $resolved['price'] ?? 0),
            'requested_quantity' => $requestedQty,
            'available_stock' => $availableStock,
            'source' => $data['source'] ?? 'product_page',
            'is_guest' => $isGuest,
            'customer_user_id' => $customer?->id,
            'customer_name' => $customerName,
            'customer_phone' => $isGuest ? null : ($customer->phone ?: null),
            'customer_email' => $isGuest ? null : ($customer->email ?: null),
            'requested_at' => now('Africa/Cairo')->format('Y-m-d H:i'),
        ];

        $entry = DB::transaction(function () use ($dedupPrefix, $payload, $product) {
            // Serialize same-product submissions, including the first request, across workers.
            Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $existing = StoreOutbox::where('kind', 'product.stock_request')
                ->where('deduplication_key', 'like', $dedupPrefix . '%')
                ->where('created_at', '>', now()->subMinutes(5))->latest('id')->first();
            if ($existing) return $existing;
            $entry = $this->outbox->enqueue('product.stock_request', $dedupPrefix . Str::uuid(), $payload);
            // Shared hosting: persist only; the existing scheduled outbox drain processes sync jobs.
            if (config('queue.default') !== 'sync') {
                DB::afterCommit(function () use ($entry) {
                    try { ProcessStoreOutboxEntry::dispatch($entry->id); }
                    catch (\Throwable $e) { Log::warning('Stock request awaits scheduled outbox delivery', ['outbox_id'=>$entry->id,'exception_class'=>get_class($e)]); }
                });
            }
            return $entry;
        }, 3);

        return [
            'request_id' => $entry->id,
            'product_id' => (int) $product->id,
            'variant_id' => $variant ? (int) $variant['id'] : null,
            'requested_quantity' => $requestedQty,
            'available_stock' => $availableStock,
            'requester_type' => $isGuest ? 'guest' : 'customer',
        ];
    }
}
