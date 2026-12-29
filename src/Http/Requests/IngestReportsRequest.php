<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class IngestReportsRequest extends FormRequest
{
    /**
     * Authorize the authenticated report snapshot ingest request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Define validation rules for allowlisted Tally report snapshots.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $allowedTypes = (array) config('tally-sync.allowed_report_types', []);

        return [
            'tally_company_id' => ['required', 'integer', 'min:1'],
            'sync_batch_id' => ['nullable', 'string', 'max:64'],
            'chunk_index' => ['nullable', 'integer', 'min:0'],
            'total_chunks' => ['nullable', 'integer', 'min:1'],
            'reports' => ['required', 'array', 'min:1', 'max:50'],
            'reports.*.report_type' => ['required', 'string', Rule::in($allowedTypes)],
            'reports.*.period_from' => ['required', 'date_format:Y-m-d'],
            'reports.*.period_to' => ['required', 'date_format:Y-m-d'],
            'reports.*.alt_mst_id' => ['nullable', 'integer', 'min:0'],
            'reports.*.alt_vch_id' => ['nullable', 'integer', 'min:0'],
            'reports.*.payload' => ['required_without:reports.*.payload_json', 'array'],
            'reports.*.payload_json' => ['required_without:reports.*.payload', 'string'],
            'reports.*.is_balanced' => ['nullable', 'boolean'],
            'reports.*.checksum_sha256' => ['nullable', 'string', 'size:64'],
            'reports.*.fetched_at' => ['nullable', 'date'],
        ];
    }

    /**
     * Ensure X-Idempotency-Key header is present on report ingest requests.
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
     * Normalize report date fields and empty strings prior to validation.
     */
    protected function prepareForValidation(): void
    {
        $reports = $this->input('reports');

        if (is_array($reports)) {
            foreach ($reports as $index => $report) {
                if (! is_array($report)) {
                    continue;
                }

                $reports[$index]['period_from'] = InputNormalizer::nullableDate($report['period_from'] ?? null);
                $reports[$index]['period_to'] = InputNormalizer::nullableDate($report['period_to'] ?? null);
                $reports[$index]['checksum_sha256'] = InputNormalizer::nullableString($report['checksum_sha256'] ?? null, 64);
                $reports[$index]['fetched_at'] = InputNormalizer::nullableString($report['fetched_at'] ?? null);
            }
        }

        $this->merge([
            'sync_batch_id' => InputNormalizer::nullableString($this->input('sync_batch_id'), 64),
            'reports' => $reports,
        ]);
    }
}
