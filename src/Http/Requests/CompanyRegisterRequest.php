<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class CompanyRegisterRequest extends FormRequest
{
    /**
     * Authorize the authenticated company registration request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for registering or updating a Tally company.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_guid' => ['required', 'string', 'max:64'],
            'company_number' => ['nullable', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:191'],
            'formal_name' => ['nullable', 'string', 'max:191'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'state_name' => ['nullable', 'string', 'max:80'],
            'books_from' => ['required', 'date_format:Y-m-d'],
            'starting_from' => ['nullable', 'date_format:Y-m-d'],
            'ending_at' => ['nullable', 'date_format:Y-m-d'],
            'last_voucher_date' => ['nullable', 'date_format:Y-m-d'],
            'is_edit_log_enabled' => ['nullable', 'boolean'],
            'source_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'source_label' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * Normalize empty string and compact YYYYMMDD dates prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $rawSourcePort = $this->input('source_port');

        $this->merge([
            'company_guid' => InputNormalizer::nullableString($this->input('company_guid'), 64),
            'company_number' => trim((string) ($this->input('company_number') ?? '')),
            'name' => InputNormalizer::nullableString($this->input('name'), 191),
            'formal_name' => InputNormalizer::nullableString($this->input('formal_name'), 191),
            'gstin' => InputNormalizer::nullableString($this->input('gstin'), 20),
            'state_name' => InputNormalizer::nullableString($this->input('state_name'), 80),
            'books_from' => InputNormalizer::nullableDate($this->input('books_from')),
            'starting_from' => InputNormalizer::nullableDate($this->input('starting_from')),
            'ending_at' => InputNormalizer::nullableDate($this->input('ending_at')),
            'last_voucher_date' => InputNormalizer::nullableDate($this->input('last_voucher_date')),
            'source_port' => (
                $rawSourcePort === null
                || $rawSourcePort === ''
            ) ? null : $rawSourcePort,
            'source_label' => InputNormalizer::nullableString($this->input('source_label'), 80),
        ]);
    }
}
