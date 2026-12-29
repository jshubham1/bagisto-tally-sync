<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class StoreReminderRuleRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user auto-reminder rule request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for creating or updating a cloud auto-reminder rule.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:120'],
            'scope_type' => ['required', 'string', Rule::in(['all_debtors', 'ledger_group', 'party'])],
            'scope_value' => ['nullable', 'string', 'max:191'],
            'channel' => ['required', 'string', Rule::in(['email', 'whatsapp_cloud', 'sms'])],
            'cadence' => ['required', 'string', Rule::in(['on_due', 'before_due', 'after_due', 'daily', 'weekly', 'monthly'])],
            'offset_days' => ['nullable', 'integer', 'min:-365', 'max:365'],
            'send_time_ist' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}$/'],
            'min_overdue_amount' => ['nullable', 'numeric', 'min:0'],
            'template_locale' => ['nullable', 'string', Rule::in(TallyLocale::SUPPORTED)],
            'auto_stop_on_paid' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Normalize empty string inputs into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'scope_value' => InputNormalizer::nullableString($this->input('scope_value'), 191),
            'send_time_ist' => InputNormalizer::nullableString($this->input('send_time_ist'), 5) ?? '10:00',
        ]);
    }
}
