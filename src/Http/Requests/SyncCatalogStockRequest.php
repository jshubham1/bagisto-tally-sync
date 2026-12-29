<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncCatalogStockRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user opt-in catalog sync request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for previewing or applying opt-in catalog stock and HSN/GST sync.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'dry_run' => ['sometimes', 'boolean'],
            'auto_sync_stock' => ['sometimes', 'boolean'],
            'auto_sync_hsn_gst' => ['sometimes', 'boolean'],
            'stock_item_guids' => ['nullable', 'array'],
            'stock_item_guids.*' => ['string', 'max:64'],
            'godowns' => ['nullable', 'array'],
            'godowns.*.id' => ['required_with:godowns', 'integer', 'min:1'],
            'godowns.*.inventory_source_id' => ['nullable', 'integer', 'min:1'],
            'godowns.*.sync_to_bagisto' => ['sometimes', 'boolean'],
        ];
    }
}
