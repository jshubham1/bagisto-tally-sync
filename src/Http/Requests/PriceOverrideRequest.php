<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PriceOverrideRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user price sync override request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for Super-Admin catalog price sync opt-in overrides.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'auto_sync_price' => ['sometimes', 'boolean'],
            'mapping_id' => ['nullable', 'integer', 'min:1'],
            'sync_price_enabled' => ['sometimes', 'boolean'],
        ];
    }
}
