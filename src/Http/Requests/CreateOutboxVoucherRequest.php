<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class CreateOutboxVoucherRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user voucher or master creation request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for creating or previewing any of the 14 voucher types or masters.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creatableTypes = array_values(array_diff(OutboxWriteService::ALLOWED_ENTITY_TYPES, ['voucher_cancel']));

        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'entity_type' => ['required', 'string', Rule::in($creatableTypes)],
            'posting_mode' => ['nullable', 'string', Rule::in(['optional', 'regular'])],
            'voucher_type' => ['nullable', 'string', 'max:80'],
            'voucher_date' => ['nullable', 'date_format:Y-m-d'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'party_ledger_guid' => ['nullable', 'string', 'max:64'],
            'party_name' => ['nullable', 'string', 'max:255'],
            'party_gstin' => ['nullable', 'string', 'max:20'],
            'place_of_supply' => ['nullable', 'string', 'max:80'],
            'cost_centre_name' => ['nullable', 'string', 'max:120'],
            'narration' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'total_amount' => ['nullable', 'numeric'],
            'total_amount_paise' => ['nullable', 'integer'],
            'ledger_entries' => ['nullable', 'array'],
            'ledger_entries.*.ledger_guid' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.ledger_name' => ['required_with:ledger_entries', 'string', 'max:255'],
            'ledger_entries.*.is_party_ledger' => ['sometimes', 'boolean'],
            'ledger_entries.*.is_debit' => ['sometimes', 'boolean'],
            'ledger_entries.*.signed_amount' => ['nullable', 'numeric'],
            'ledger_entries.*.signed_amount_paise' => ['nullable', 'integer'],
            'ledger_entries.*.tax_type' => ['nullable', 'string', Rule::in(['cgst', 'sgst', 'utgst', 'igst'])],
            'lines' => ['nullable', 'array'],
            'lines.*.stock_item_guid' => ['nullable', 'string', 'max:64'],
            'lines.*.stock_item_name' => ['nullable', 'string', 'max:255'],
            'lines.*.godown_name' => ['nullable', 'string', 'max:191'],
            'lines.*.batch_name' => ['nullable', 'string', 'max:120'],
            'lines.*.unit' => ['nullable', 'string', 'max:40'],
            'lines.*.hsn_code' => ['nullable', 'string', 'max:20'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.gst_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.direction' => ['nullable', 'string', Rule::in(['in', 'out'])],
            'master_name' => ['nullable', 'string', 'max:255'],
            'parent_group' => ['nullable', 'string', 'max:191'],
            'mobile' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:191'],
            'address_text' => ['nullable', 'string', 'max:1000'],
            'base_unit' => ['nullable', 'string', 'max:40'],
            'hsn_code' => ['nullable', 'string', 'max:20'],
            'gst_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'opening_balance' => ['nullable', 'numeric'],
        ];
    }

    /**
     * Normalize empty string fields into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'voucher_date' => InputNormalizer::nullableDate($this->input('voucher_date')),
            'party_ledger_guid' => InputNormalizer::nullableString($this->input('party_ledger_guid'), 64),
            'party_name' => InputNormalizer::nullableString($this->input('party_name'), 255),
            'party_gstin' => InputNormalizer::nullableString($this->input('party_gstin'), 20),
            'place_of_supply' => InputNormalizer::nullableString($this->input('place_of_supply'), 80),
            'reference_no' => InputNormalizer::nullableString($this->input('reference_no'), 80),
            'cost_centre_name' => InputNormalizer::nullableString($this->input('cost_centre_name'), 120),
            'narration' => InputNormalizer::nullableString($this->input('narration'), 2000),
            'master_name' => InputNormalizer::nullableString($this->input('master_name'), 255),
            'parent_group' => InputNormalizer::nullableString($this->input('parent_group'), 191),
            'mobile' => InputNormalizer::nullableString($this->input('mobile'), 32),
            'email' => InputNormalizer::nullableString($this->input('email'), 191),
            'hsn_code' => InputNormalizer::nullableString($this->input('hsn_code'), 20),
        ]);
    }
}
