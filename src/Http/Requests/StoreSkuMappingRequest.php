<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSkuMappingRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user SKU mapping request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for mapping a Tally stock item to a leaf simple SKU.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'tally_stock_item_id' => ['required', 'integer', 'min:1'],
            'product_id' => ['required', 'integer', 'min:1'],
            'match_method' => ['nullable', 'string', Rule::in(['exact_sku', 'part_no', 'alias', 'manual'])],
            'qty_multiplier' => ['nullable', 'numeric', 'gt:0', 'max:10000'],
            'sync_stock_enabled' => ['sometimes', 'boolean'],
            'sync_hsn_gst_enabled' => ['sometimes', 'boolean'],
        ];
    }
}
