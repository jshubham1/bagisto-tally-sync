<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BackupCompleteRequest extends FormRequest
{
    /**
     * Authorize every authenticated connector request reaching this form request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Return validation rules for completing an encrypted cloud backup session.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ciphertext_sha256' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'encrypted_bytes' => ['required', 'integer', 'min:1'],
            'parts' => ['nullable', 'array'],
            'parts.*.part_number' => ['required_with:parts', 'integer', 'min:1'],
            'parts.*.etag' => ['required_with:parts', 'string', 'max:128'],
        ];
    }
}
