<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class OutboxLeaseRequest extends FormRequest
{
    /**
     * Authorize every authenticated connector request reaching this form request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Return validation rules for leasing eligible outbox jobs.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tally_company_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * Normalize empty string parameters to null prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'tally_company_id' => InputNormalizer::nullableInt($this->input('tally_company_id')),
            'limit' => InputNormalizer::nullableInt($this->input('limit')),
        ]);
    }
}
