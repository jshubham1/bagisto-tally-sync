<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class OutboxAckRequest extends FormRequest
{
    /**
     * Authorize every authenticated connector request reaching this form request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Return validation rules for acknowledging an executed outbox job.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lease_token' => ['required', 'string', 'max:64'],
            'status' => ['required', 'string', Rule::in(OutboxWriteService::ALLOWED_ACK_STATUSES)],
            'tally_guid' => ['nullable', 'string', 'max:64'],
            'tally_master_id' => ['nullable'],
            'tally_voucher_number' => ['nullable', 'string', 'max:80'],
            'counters' => ['nullable', 'array'],
            'readback_verdict' => ['nullable', 'string', Rule::in(['confirmed', 'cancelled_verified', 'mismatch', 'not_found', 'failed'])],
            'request_sha256' => ['nullable', 'string', 'size:64'],
            'request_xml' => ['nullable', 'string'],
            'response_xml' => ['nullable', 'string'],
            'error_code' => ['nullable', 'string', 'max:64'],
            'error_message' => ['nullable', 'string'],
            'duration_ms' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * Normalize optional empty string inputs to null prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'tally_guid' => InputNormalizer::nullableString($this->input('tally_guid'), 64),
            'tally_master_id' => InputNormalizer::nullableString($this->input('tally_master_id'), 32),
            'tally_voucher_number' => InputNormalizer::nullableString($this->input('tally_voucher_number'), 80),
            'readback_verdict' => InputNormalizer::nullableString($this->input('readback_verdict'), 24),
            'request_sha256' => InputNormalizer::nullableString($this->input('request_sha256'), 64),
            'error_code' => InputNormalizer::nullableString($this->input('error_code'), 64),
            'error_message' => InputNormalizer::nullableString($this->input('error_message')),
            'duration_ms' => InputNormalizer::nullableInt($this->input('duration_ms')),
        ]);
    }
}
