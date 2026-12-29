<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class HeartbeatRequest extends FormRequest
{
    /**
     * Authorize the authenticated connector heartbeat request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for connector heartbeats.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'machine_name' => ['nullable', 'string', 'max:120'],
            'os_version' => ['nullable', 'string', 'max:80'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'tally_app_name' => ['nullable', 'string', 'max:80'],
            'tally_version' => ['nullable', 'string', 'max:64'],
            'tally_edition' => ['nullable', 'string', 'max:40'],
            'is_educational_mode' => ['nullable', 'boolean'],
            'diagnostics' => ['nullable', 'array'],
            'loaded_companies' => ['nullable', 'array', 'max:100'],
            'loaded_companies.*.company_guid' => ['nullable', 'string', 'max:64'],
            'loaded_companies.*.company_number' => ['nullable', 'string', 'max:32'],
            'loaded_companies.*.books_from' => ['nullable', 'string', 'max:16'],
            'loaded_companies.*.alt_mst_id' => ['nullable', 'integer', 'min:0'],
            'loaded_companies.*.alt_vch_id' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * Normalize empty string fields to null prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'machine_name' => InputNormalizer::nullableString($this->input('machine_name'), 120),
            'os_version' => InputNormalizer::nullableString($this->input('os_version'), 80),
            'agent_version' => InputNormalizer::nullableString($this->input('agent_version'), 32),
            'tally_app_name' => InputNormalizer::nullableString($this->input('tally_app_name'), 80),
            'tally_version' => InputNormalizer::nullableString($this->input('tally_version'), 64),
            'tally_edition' => InputNormalizer::nullableString($this->input('tally_edition'), 40),
        ]);
    }
}
