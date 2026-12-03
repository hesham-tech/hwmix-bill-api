<?php

namespace Modules\Store\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// يتحقق من صحة بيانات طلب توفير كمية إضافية من منتج بالمتجر
class StoreStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'variant_id' => ['nullable', 'integer', 'min:1'],
            'requested_quantity' => ['required', 'integer', 'min:1', 'max:999999'],
            'source' => ['nullable', 'in:product_page,cart'],
        ];
    }

    public function messages(): array
    {
        return [
            'requested_quantity.required' => 'يرجى تحديد الكمية المطلوبة.',
            'requested_quantity.integer' => 'يجب أن تكون الكمية رقماً صحيحاً.',
            'requested_quantity.min' => 'يجب أن لا تقل الكمية المطلوبة عن 1.',
            'requested_quantity.max' => 'الكمية المطلوبة تتجاوز الحد المسموح به.',
            'variant_id.integer' => 'معرف خيار المنتج غير صالح.',
            'source.in' => 'مصدر الطلب غير معروف.',
        ];
    }
}
