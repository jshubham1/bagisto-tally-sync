<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Services\BackupService;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class BackupInitRequest extends FormRequest
{
    /**
     * Authorize every authenticated connector request reaching this form request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Return validation rules for initializing a cloud backup upload session.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxChunkBytes = (int) config('tally-sync.security.max_backup_chunk_bytes', 10485760);

        return [
            'tally_company_id' => ['required', 'integer', 'min:1'],
            'backup_uuid' => ['required', 'uuid'],
            'company_folder_number' => ['required', 'string', 'max:32'],
            'snapshot_method' => ['required', 'string', Rule::in(BackupService::ALLOWED_SNAPSHOT_METHODS)],
            'alt_mst_id' => ['nullable', 'integer', 'min:0'],
            'alt_vch_id' => ['nullable', 'integer', 'min:0'],
            'tally_version' => ['nullable', 'string', 'max:64'],
            'uncompressed_bytes' => ['nullable', 'integer', 'min:0'],
            'encrypted_bytes' => ['nullable', 'integer', 'min:0'],
            'file_count' => ['nullable', 'integer', 'min:0'],
            'chunk_size_bytes' => ['nullable', 'integer', 'min:65536', 'max:'.$maxChunkBytes],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:10000'],
            'encryption_alg' => ['nullable', 'string', 'max:32'],
            'kdf_alg' => ['nullable', 'string', 'max:32'],
            'key_fingerprint' => ['required', 'string', 'size:16'],
            'manifest_json' => ['nullable', 'array'],
        ];
    }

    /**
     * Normalize optional empty string inputs to null prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'alt_mst_id' => InputNormalizer::nullableInt($this->input('alt_mst_id')),
            'alt_vch_id' => InputNormalizer::nullableInt($this->input('alt_vch_id')),
            'tally_version' => InputNormalizer::nullableString($this->input('tally_version'), 64),
            'encryption_alg' => InputNormalizer::nullableString($this->input('encryption_alg'), 32),
            'kdf_alg' => InputNormalizer::nullableString($this->input('kdf_alg'), 32),
        ]);
    }
}
