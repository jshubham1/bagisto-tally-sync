<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class PinBackupRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user backup pin request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for pinning or unpinning an encrypted cloud backup snapshot.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_pinned' => ['required', 'boolean'],
            'pin_label' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Normalize empty string pin label into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'pin_label' => InputNormalizer::nullableString($this->input('pin_label'), 120),
        ]);
    }
}
