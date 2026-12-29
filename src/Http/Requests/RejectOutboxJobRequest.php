<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class RejectOutboxJobRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user outbox rejection request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for rejecting an awaiting-approval outbox job.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * Normalize empty string reason into null so required validation rejects blank values.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'reason' => InputNormalizer::nullableString($this->input('reason'), 1000),
        ]);
    }
}
