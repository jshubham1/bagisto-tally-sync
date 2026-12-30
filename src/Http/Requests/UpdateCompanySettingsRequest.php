<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class UpdateCompanySettingsRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user settings update request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for company write policy, locks, and default ledger selectors.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'min_writable_date' => ['nullable', 'date_format:Y-m-d'],
            'is_sandbox' => ['sometimes', 'boolean'],
            'sync_enabled' => ['sometimes', 'boolean'],
            'default_posting_mode' => ['nullable', 'string', Rule::in(['optional', 'regular'])],
            'voucher_modes' => ['nullable', 'array'],
            'voucher_modes.*' => ['string', Rule::in(['optional', 'regular'])],
            'require_two_step_approval_above_paise' => ['nullable', 'integer', 'min:0'],
            'round_off_limit_paise' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'allow_cancel_external_vouchers' => ['sometimes', 'boolean'],
            'auto_sync_stock' => ['sometimes', 'boolean'],
            'auto_sync_hsn_gst' => ['sometimes', 'boolean'],
            'auto_sync_price' => ['sometimes', 'boolean'],
            'book_mode' => ['nullable', 'string', Rule::in(['auto', 'gst', 'non_gst'])],
            'upi_vpa' => ['nullable', 'string', 'max:120'],
            'default_sales_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_purchase_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_cgst_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_sgst_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_igst_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_bank_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_round_off_ledger_guid' => ['nullable', 'string', 'max:64'],
            'default_godown_guid' => ['nullable', 'string', 'max:64'],
            'digest_email' => ['nullable', 'email', 'max:191'],
            'monthly_report_email' => ['nullable', 'email', 'max:191'],
            'backup_enabled' => ['sometimes', 'boolean'],
            'backup_cadence' => ['nullable', 'string', Rule::in(['daily', 'weekly', 'monthly', 'manual'])],
            'backup_time_ist' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}$/'],
        ];
    }

    /**
     * Normalize empty string fields into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'min_writable_date' => InputNormalizer::nullableDate($this->input('min_writable_date')),
            'book_mode' => InputNormalizer::nullableString($this->input('book_mode'), 16),
            'upi_vpa' => InputNormalizer::nullableString($this->input('upi_vpa'), 120),
            'default_sales_ledger_guid' => InputNormalizer::nullableString($this->input('default_sales_ledger_guid'), 64),
            'default_purchase_ledger_guid' => InputNormalizer::nullableString($this->input('default_purchase_ledger_guid'), 64),
            'default_cgst_ledger_guid' => InputNormalizer::nullableString($this->input('default_cgst_ledger_guid'), 64),
            'default_sgst_ledger_guid' => InputNormalizer::nullableString($this->input('default_sgst_ledger_guid'), 64),
            'default_igst_ledger_guid' => InputNormalizer::nullableString($this->input('default_igst_ledger_guid'), 64),
            'default_bank_ledger_guid' => InputNormalizer::nullableString($this->input('default_bank_ledger_guid'), 64),
            'default_round_off_ledger_guid' => InputNormalizer::nullableString($this->input('default_round_off_ledger_guid'), 64),
            'default_godown_guid' => InputNormalizer::nullableString($this->input('default_godown_guid'), 64),
            'digest_email' => InputNormalizer::nullableString($this->input('digest_email'), 191),
            'monthly_report_email' => InputNormalizer::nullableString($this->input('monthly_report_email'), 191),
            'backup_cadence' => InputNormalizer::nullableString($this->input('backup_cadence'), 20),
            'backup_time_ist' => InputNormalizer::nullableString($this->input('backup_time_ist'), 5),
        ]);
    }
}
