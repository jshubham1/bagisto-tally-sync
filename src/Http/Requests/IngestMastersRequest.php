<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class IngestMastersRequest extends FormRequest
{
    /**
     * Authorize the authenticated masters ingest request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for masters ingest chunks.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxRows = (int) config('tally-sync.security.max_batch_rows', 500);

        return [
            'tally_company_id' => ['required', 'integer', 'min:1'],
            'sync_batch_id' => ['nullable', 'string', 'max:64'],
            'chunk_index' => ['nullable', 'integer', 'min:0'],
            'total_chunks' => ['nullable', 'integer', 'min:1'],
            'alter_id_from' => ['nullable', 'integer', 'min:0'],
            'alter_id_to' => ['nullable', 'integer', 'min:0'],
            'reset_cursor' => ['nullable', 'boolean'],
            'units' => ['nullable', 'array', "max:{$maxRows}"],
            'voucher_types' => ['nullable', 'array', "max:{$maxRows}"],
            'stock_groups' => ['nullable', 'array', "max:{$maxRows}"],
            'stock_groups.*.tally_guid' => ['required', 'string', 'max:64'],
            'stock_groups.*.name' => ['required', 'string', 'max:191'],
            'godowns' => ['nullable', 'array', "max:{$maxRows}"],
            'godowns.*.tally_guid' => ['required', 'string', 'max:64'],
            'godowns.*.name' => ['required', 'string', 'max:191'],
            'stock_items' => ['nullable', 'array', "max:{$maxRows}"],
            'stock_items.*.tally_guid' => ['required', 'string', 'max:64'],
            'stock_items.*.name' => ['required', 'string', 'max:255'],
            'ledgers' => ['nullable', 'array', "max:{$maxRows}"],
            'ledgers.*.tally_guid' => ['required', 'string', 'max:64'],
            'ledgers.*.name' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Validate combined row count and required idempotency header.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $idempotencyKey = trim((string) $this->header('X-Idempotency-Key', ''));

            if (
                $idempotencyKey === ''
                || strlen($idempotencyKey) > 128
            ) {
                $validator->errors()->add('X-Idempotency-Key', 'A valid X-Idempotency-Key header is required.');
            }

            $totalRows = count((array) $this->input('stock_groups', []))
                + count((array) $this->input('godowns', []))
                + count((array) $this->input('stock_items', []))
                + count((array) $this->input('ledgers', []));

            $maxRows = (int) config('tally-sync.security.max_batch_rows', 500);

            if ($totalRows > $maxRows) {
                $validator->errors()->add('stock_items', "Combined master rows cannot exceed {$maxRows} per request.");
            }
        });
    }

    /**
     * Normalize empty string metadata fields to null prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'sync_batch_id' => InputNormalizer::nullableString($this->input('sync_batch_id'), 64),
            'alter_id_from' => InputNormalizer::nullableInt($this->input('alter_id_from')),
            'alter_id_to' => InputNormalizer::nullableInt($this->input('alter_id_to')),
        ]);
    }
}
