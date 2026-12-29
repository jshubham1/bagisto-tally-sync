<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class PairRequest extends FormRequest
{
    /**
     * Authorize the incoming pairing request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for one-time pairing exchange.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pairing_code' => ['required', 'string', 'max:32'],
            'name' => ['nullable', 'string', 'max:120'],
            'machine_name' => ['required', 'string', 'max:120'],
            'os_version' => ['required', 'string', 'max:80'],
            'agent_version' => ['required', 'string', 'max:32'],
        ];
    }

    /**
     * Normalize empty string inputs to null prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'pairing_code' => $this->input('pairing_code', $this->input('code')),
            'name' => InputNormalizer::nullableString($this->input('name'), 120),
            'machine_name' => InputNormalizer::nullableString($this->input('machine_name'), 120),
            'os_version' => InputNormalizer::nullableString($this->input('os_version'), 80),
            'agent_version' => InputNormalizer::nullableString($this->input('agent_version'), 32),
        ]);
    }
}
