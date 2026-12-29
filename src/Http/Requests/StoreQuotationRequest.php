<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class StoreQuotationRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user quotation creation or update request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for creating or updating a non-accounting quotation.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'quote_number' => ['nullable', 'string', 'max:64'],
            'quote_date' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'party_ledger_guid' => ['nullable', 'string', 'max:64'],
            'party_name' => ['required', 'string', 'max:255'],
            'party_mobile' => ['nullable', 'string', 'max:32'],
            'party_gstin' => ['nullable', 'string', 'max:20'],
            'terms_text' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.stock_item_guid' => ['nullable', 'string', 'max:64'],
            'items.*.stock_item_name' => ['required', 'string', 'max:255'],
            'items.*.hsn_code' => ['nullable', 'string', 'max:20'],
            'items.*.unit' => ['nullable', 'string', 'max:40'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.rate' => ['required', 'numeric', 'min:0'],
            'items.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.gst_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * Normalize empty string fields into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'quote_number' => InputNormalizer::nullableString($this->input('quote_number'), 64),
            'quote_date' => InputNormalizer::nullableDate($this->input('quote_date')),
            'valid_until' => InputNormalizer::nullableDate($this->input('valid_until')),
            'party_ledger_guid' => InputNormalizer::nullableString($this->input('party_ledger_guid'), 64),
            'party_mobile' => InputNormalizer::nullableString($this->input('party_mobile'), 32),
            'party_gstin' => InputNormalizer::nullableString($this->input('party_gstin'), 20),
            'terms_text' => InputNormalizer::nullableString($this->input('terms_text'), 2000),
        ]);
    }
}
