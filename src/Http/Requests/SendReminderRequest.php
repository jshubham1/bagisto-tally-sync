<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class SendReminderRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user instant or bulk reminder request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for dispatching instant or bulk payment reminders.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'ledger_guid' => ['required_without:ledger_guids', 'nullable', 'string', 'max:64'],
            'ledger_guids' => ['required_without:ledger_guid', 'nullable', 'array', 'min:1'],
            'ledger_guids.*' => ['string', 'max:64'],
            'channel' => ['nullable', 'string', Rule::in(['whatsapp_wa_me', 'whatsapp_cloud', 'email', 'sms'])],
            'locale' => ['nullable', 'string', Rule::in(TallyLocale::SUPPORTED)],
            'bill_name' => ['nullable', 'string', 'max:128'],
        ];
    }

    /**
     * Normalize empty string inputs into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'ledger_guid' => InputNormalizer::nullableString($this->input('ledger_guid'), 64),
            'bill_name' => InputNormalizer::nullableString($this->input('bill_name'), 128),
        ]);
    }
}
