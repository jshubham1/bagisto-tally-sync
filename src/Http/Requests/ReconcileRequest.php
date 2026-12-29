<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class ReconcileRequest extends FormRequest
{
    /**
     * Authorize the authenticated reconciliation request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for soft-delete and voucher-number shift reconciliation.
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
            'reset_cursors' => ['nullable', 'boolean'],
            'deleted_voucher_guids' => ['nullable', 'array', "max:{$maxRows}"],
            'deleted_voucher_guids.*' => ['string', 'max:64'],
            'deleted_stock_item_guids' => ['nullable', 'array', "max:{$maxRows}"],
            'deleted_stock_item_guids.*' => ['string', 'max:64'],
            'deleted_ledger_guids' => ['nullable', 'array', "max:{$maxRows}"],
            'deleted_ledger_guids.*' => ['string', 'max:64'],
            'deleted_stock_group_guids' => ['nullable', 'array', "max:{$maxRows}"],
            'deleted_stock_group_guids.*' => ['string', 'max:64'],
            'deleted_godown_guids' => ['nullable', 'array', "max:{$maxRows}"],
            'deleted_godown_guids.*' => ['string', 'max:64'],
            'voucher_number_patches' => ['nullable', 'array', "max:{$maxRows}"],
            'voucher_number_patches.*.tally_guid' => ['required', 'string', 'max:64'],
            'voucher_number_patches.*.voucher_number' => ['nullable', 'string', 'max:80'],
            'voucher_number_patches.*.alter_id' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * Ensure X-Idempotency-Key header is present on reconciliation requests.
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
     * Normalize empty string metadata fields prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'sync_batch_id' => InputNormalizer::nullableString($this->input('sync_batch_id'), 64),
        ]);
    }
}
