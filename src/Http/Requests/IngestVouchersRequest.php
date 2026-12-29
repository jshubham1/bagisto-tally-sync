<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class IngestVouchersRequest extends FormRequest
{
    /**
     * Authorize the authenticated vouchers ingest request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for voucher ingest batches.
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
            'vouchers' => ['present', 'array', "max:{$maxRows}"],
            'vouchers.*.tally_guid' => ['required', 'string', 'max:64'],
            'vouchers.*.voucher_type' => ['required', 'string', 'max:80'],
            'vouchers.*.voucher_date' => ['required', 'date_format:Y-m-d'],
            'vouchers.*.lines' => ['nullable', 'array'],
            'vouchers.*.inventory_entries' => ['nullable', 'array'],
            'vouchers.*.ledger_entries' => ['nullable', 'array'],
        ];
    }

    /**
     * Ensure X-Idempotency-Key header is present on voucher ingest requests.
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
     * Normalize voucher date formats and empty metadata strings prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $vouchers = $this->input('vouchers');

        if (is_array($vouchers)) {
            foreach ($vouchers as $index => $voucher) {
                if (! is_array($voucher)) {
                    continue;
                }

                $vouchers[$index]['voucher_date'] = InputNormalizer::nullableDate($voucher['voucher_date'] ?? null);
                $vouchers[$index]['effective_date'] = InputNormalizer::nullableDate($voucher['effective_date'] ?? null);
                $vouchers[$index]['reference_date'] = InputNormalizer::nullableDate($voucher['reference_date'] ?? null);
            }
        }

        $this->merge([
            'sync_batch_id' => InputNormalizer::nullableString($this->input('sync_batch_id'), 64),
            'alter_id_from' => InputNormalizer::nullableInt($this->input('alter_id_from')),
            'alter_id_to' => InputNormalizer::nullableInt($this->input('alter_id_to')),
            'vouchers' => $vouchers,
        ]);
    }
}
