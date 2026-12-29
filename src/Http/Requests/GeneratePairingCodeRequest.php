<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class GeneratePairingCodeRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user pairing code request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for generating a one-time pairing code.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'agent_label' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Normalize empty string label input into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'agent_label' => InputNormalizer::nullableString($this->input('agent_label'), 120),
        ]);
    }
}
