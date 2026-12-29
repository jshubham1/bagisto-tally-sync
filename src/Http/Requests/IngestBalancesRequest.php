<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class IngestBalancesRequest extends FormRequest
{
    /**
     * Authorize the authenticated balances ingest request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for balances and outstanding bills snapshots.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxRows = (int) config('tally-sync.security.max_batch_rows', 500);

        return [
            'tally_company_id' => ['required', 'integer', 'min:1'],
            'sync_batch_id' => ['nullable', 'string', 'max:64'],
            'snapshot_batch_id' => ['nullable', 'string', 'max:64'],
            'chunk_index' => ['nullable', 'integer', 'min:0'],
            'total_chunks' => ['nullable', 'integer', 'min:1'],
            'is_final_chunk' => ['nullable', 'boolean'],
            'stock_balances' => ['nullable', 'array', "max:{$maxRows}"],
            'stock_balances.*.tally_guid' => ['required', 'string', 'max:64'],
            'ledger_balances' => ['nullable', 'array', "max:{$maxRows}"],
            'ledger_balances.*.tally_guid' => ['required', 'string', 'max:64'],
            'bills' => ['nullable', 'array', "max:{$maxRows}"],
            'bills.*.ledger_guid' => ['required', 'string', 'max:64'],
            'bills.*.party_name' => ['required', 'string', 'max:255'],
            'bills.*.bill_name' => ['required', 'string', 'max:128'],
            'bills.*.bill_type' => ['required', 'in:receivable,payable'],
        ];
    }

    /**
     * Ensure X-Idempotency-Key header is present on balance ingest requests.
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
        });
    }

    /**
     * Normalize empty string fields prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'sync_batch_id' => InputNormalizer::nullableString($this->input('sync_batch_id'), 64),
            'snapshot_batch_id' => InputNormalizer::nullableString($this->input('snapshot_batch_id'), 64),
        ]);
    }
}
