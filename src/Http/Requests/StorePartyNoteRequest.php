<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class StorePartyNoteRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user party note creation request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for adding a follow-up note to a party ledger.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note_type' => ['nullable', 'string', Rule::in(['manual', 'quick_reply', 'call_log', 'promise_to_pay', 'share_event'])],
            'body' => ['required', 'string', 'max:2000'],
            'next_followup_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Normalize empty string fields into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'body' => InputNormalizer::nullableString($this->input('body'), 2000),
            'next_followup_date' => InputNormalizer::nullableDate($this->input('next_followup_date')),
        ]);
    }
}
