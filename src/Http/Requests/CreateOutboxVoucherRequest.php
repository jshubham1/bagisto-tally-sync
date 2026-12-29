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
     * Define validation rules for creating, altering, or previewing all 14 vouchers and masters.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creatableTypes = array_values(array_diff(OutboxWriteService::ALLOWED_ENTITY_TYPES, ['voucher_cancel']));

        $billTypes = ['Agst Ref', 'New Ref', 'Advance', 'On Account'];

        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'entity_type' => ['required', 'string', Rule::in($creatableTypes)],
            'tally_action' => ['nullable', 'string', 'max:20'],
            'action' => ['nullable', 'string', 'max:20'],
            'posting_mode' => ['nullable', 'string', Rule::in(['optional', 'regular'])],
            'voucher_type' => ['nullable', 'string', 'max:80'],
            'voucher_date' => ['nullable', 'date_format:Y-m-d'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'reference_date' => ['nullable', 'date_format:Y-m-d'],
            'original_invoice_no' => ['nullable', 'string', 'max:80'],
            'original_invoice_date' => ['nullable', 'date_format:Y-m-d'],
            'gst_reason' => ['nullable', 'string', 'max:191'],
            'orig_vch_no' => ['nullable', 'string', 'max:80'],
            'orig_vch_date' => ['nullable', 'date_format:Y-m-d'],
            'gst_reason_for_note' => ['nullable', 'string', 'max:191'],
            'party_ledger_guid' => ['nullable', 'string', 'max:64'],
            'party_name' => ['nullable', 'string', 'max:255'],
            'party_gstin' => ['nullable', 'string', 'max:20'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'place_of_supply' => ['nullable', 'string', 'max:80'],
            'state_name' => ['nullable', 'string', 'max:80'],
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
            'ledger_entries.*.bill_allocations' => ['nullable', 'array'],
            'ledger_entries.*.bill_allocations.*.name' => ['nullable', 'string', 'max:128'],
            'ledger_entries.*.bill_allocations.*.bill_name' => ['nullable', 'string', 'max:128'],
            'ledger_entries.*.bill_allocations.*.bill_type' => ['nullable', 'string', Rule::in($billTypes)],
            'ledger_entries.*.bill_allocations.*.bill_credit_period' => ['nullable', 'string', 'max:40'],
            'ledger_entries.*.bill_allocations.*.amount' => ['nullable', 'numeric'],
            'ledger_entries.*.bill_allocations.*.amount_paise' => ['nullable', 'integer'],
            'ledger_entries.*.bill_allocations.*.signed_amount_paise' => ['nullable', 'integer'],
            'ledger_entries.*.bank_allocations' => ['nullable', 'array'],
            'ledger_entries.*.bank_allocations.*.payment_mode' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.bank_allocations.*.transaction_type' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.bank_allocations.*.transfer_mode' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.bank_allocations.*.bank_ledger_name' => ['nullable', 'string', 'max:255'],
            'ledger_entries.*.bank_allocations.*.cheque_no' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.bank_allocations.*.utr_no' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.bank_allocations.*.instrument_number' => ['nullable', 'string', 'max:64'],
            'ledger_entries.*.bank_allocations.*.date' => ['nullable', 'date_format:Y-m-d'],
            'ledger_entries.*.bank_allocations.*.instrument_date' => ['nullable', 'date_format:Y-m-d'],
            'ledger_entries.*.bank_allocations.*.payment_favouring' => ['nullable', 'string', 'max:255'],
            'ledger_entries.*.bank_allocations.*.amount' => ['nullable', 'numeric'],
            'ledger_entries.*.bank_allocations.*.amount_paise' => ['nullable', 'integer'],
            'bill_allocations' => ['nullable', 'array'],
            'bill_allocations.*.name' => ['nullable', 'string', 'max:128'],
            'bill_allocations.*.bill_name' => ['nullable', 'string', 'max:128'],
            'bill_allocations.*.bill_type' => ['nullable', 'string', Rule::in($billTypes)],
            'bill_allocations.*.bill_credit_period' => ['nullable', 'string', 'max:40'],
            'bill_allocations.*.amount' => ['nullable', 'numeric'],
            'bill_allocations.*.amount_paise' => ['nullable', 'integer'],
            'bill_allocations.*.signed_amount_paise' => ['nullable', 'integer'],
            'bank_allocations' => ['nullable', 'array'],
            'bank_allocations.*.payment_mode' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.transaction_type' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.transfer_mode' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.bank_ledger_name' => ['nullable', 'string', 'max:255'],
            'bank_allocations.*.bank_ledger_guid' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.cheque_no' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.utr_no' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.instrument_number' => ['nullable', 'string', 'max:64'],
            'bank_allocations.*.date' => ['nullable', 'date_format:Y-m-d'],
            'bank_allocations.*.instrument_date' => ['nullable', 'date_format:Y-m-d'],
            'bank_allocations.*.payment_favouring' => ['nullable', 'string', 'max:255'],
            'bank_allocations.*.amount' => ['nullable', 'numeric'],
            'bank_allocations.*.amount_paise' => ['nullable', 'integer'],
            'lines' => ['nullable', 'array'],
            'lines.*.stock_item_guid' => ['nullable', 'string', 'max:64'],
            'lines.*.stock_item_name' => ['nullable', 'string', 'max:255'],
            'lines.*.godown_name' => ['nullable', 'string', 'max:191'],
            'lines.*.batch_name' => ['nullable', 'string', 'max:120'],
            'lines.*.unit' => ['nullable', 'string', 'max:40'],
            'lines.*.hsn_code' => ['nullable', 'string', 'max:20'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0'],
            'lines.*.billed_qty' => ['nullable', 'numeric', 'min:0'],
            'lines.*.actual_qty' => ['nullable', 'numeric', 'min:0'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0'],
            'lines.*.rate_paise' => ['nullable', 'integer', 'min:0'],
            'lines.*.amount' => ['nullable', 'numeric'],
            'lines.*.amount_paise' => ['nullable', 'integer'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.gst_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.direction' => ['nullable', 'string', Rule::in(['in', 'out'])],
            'lines.*.accounting_ledger_name' => ['nullable', 'string', 'max:255'],
            'lines.*.order_no' => ['nullable', 'string', 'max:80'],
            'lines.*.order_due_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.tracking_number' => ['nullable', 'string', 'max:80'],
            'master_name' => ['nullable', 'string', 'max:255'],
            'parent_group' => ['nullable', 'string', 'max:191'],
            'target_tally_guid' => ['nullable', 'string', 'max:64'],
            'mobile' => ['nullable', 'string', 'max:32'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:191'],
            'address_text' => ['nullable', 'string', 'max:1000'],
            'address_lines' => ['nullable', 'array'],
            'address_lines.*' => ['nullable', 'string', 'max:255'],
            'pincode' => ['nullable', 'string', 'max:16'],
            'country' => ['nullable', 'string', 'max:64'],
            'gst_registration_type' => ['nullable', 'string', 'max:64'],
            'is_bill_wise_on' => ['sometimes', 'boolean'],
            'bill_credit_period' => ['nullable', 'string', 'max:40'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'base_unit' => ['nullable', 'string', 'max:40'],
            'part_no' => ['nullable', 'string', 'max:80'],
            'category_name' => ['nullable', 'string', 'max:191'],
            'hsn_code' => ['nullable', 'string', 'max:20'],
            'hsn_description' => ['nullable', 'string', 'max:255'],
            'gst_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'gst_type_of_supply' => ['nullable', 'string', Rule::in(['Goods', 'Services'])],
            'taxability' => ['nullable', 'string', Rule::in(['Taxable', 'Exempt', 'Nil Rated'])],
            'opening_balance' => ['nullable', 'numeric'],
            'opening_qty' => ['nullable', 'numeric'],
            'opening_rate' => ['nullable', 'numeric'],
        ];
    }

    /**
     * Normalize empty string fields into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'tally_action' => InputNormalizer::nullableString($this->input('tally_action'), 20),
            'action' => InputNormalizer::nullableString($this->input('action'), 20),
            'voucher_date' => InputNormalizer::nullableDate($this->input('voucher_date')),
            'reference_date' => InputNormalizer::nullableDate($this->input('reference_date')),
            'original_invoice_no' => InputNormalizer::nullableString($this->input('original_invoice_no'), 80),
            'original_invoice_date' => InputNormalizer::nullableDate($this->input('original_invoice_date')),
            'gst_reason' => InputNormalizer::nullableString($this->input('gst_reason'), 191),
            'orig_vch_no' => InputNormalizer::nullableString($this->input('orig_vch_no'), 80),
            'orig_vch_date' => InputNormalizer::nullableDate($this->input('orig_vch_date')),
            'gst_reason_for_note' => InputNormalizer::nullableString($this->input('gst_reason_for_note'), 191),
            'party_ledger_guid' => InputNormalizer::nullableString($this->input('party_ledger_guid'), 64),
            'party_name' => InputNormalizer::nullableString($this->input('party_name'), 255),
            'party_gstin' => InputNormalizer::nullableString($this->input('party_gstin'), 20),
            'gstin' => InputNormalizer::nullableString($this->input('gstin'), 20),
            'place_of_supply' => InputNormalizer::nullableString($this->input('place_of_supply'), 80),
            'state_name' => InputNormalizer::nullableString($this->input('state_name'), 80),
            'reference_no' => InputNormalizer::nullableString($this->input('reference_no'), 80),
            'cost_centre_name' => InputNormalizer::nullableString($this->input('cost_centre_name'), 120),
            'narration' => InputNormalizer::nullableString($this->input('narration'), 2000),
            'master_name' => InputNormalizer::nullableString($this->input('master_name'), 255),
            'parent_group' => InputNormalizer::nullableString($this->input('parent_group'), 191),
            'target_tally_guid' => InputNormalizer::nullableString($this->input('target_tally_guid'), 64),
            'mobile' => InputNormalizer::nullableString($this->input('mobile'), 32),
            'phone' => InputNormalizer::nullableString($this->input('phone'), 32),
            'email' => InputNormalizer::nullableString($this->input('email'), 191),
            'address_text' => InputNormalizer::nullableString($this->input('address_text'), 1000),
            'pincode' => InputNormalizer::nullableString($this->input('pincode'), 16),
            'country' => InputNormalizer::nullableString($this->input('country'), 64),
            'gst_registration_type' => InputNormalizer::nullableString($this->input('gst_registration_type'), 64),
            'bill_credit_period' => InputNormalizer::nullableString($this->input('bill_credit_period'), 40),
            'part_no' => InputNormalizer::nullableString($this->input('part_no'), 80),
            'category_name' => InputNormalizer::nullableString($this->input('category_name'), 191),
            'hsn_code' => InputNormalizer::nullableString($this->input('hsn_code'), 20),
            'hsn_description' => InputNormalizer::nullableString($this->input('hsn_description'), 255),
        ]);
    }
}
