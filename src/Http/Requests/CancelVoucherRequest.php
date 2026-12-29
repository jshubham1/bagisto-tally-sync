<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class CancelVoucherRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user safe voucher cancellation request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for safe ACTION="Cancel" voucher reversal.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Normalize empty string reason input into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'reason' => InputNormalizer::nullableString($this->input('reason'), 500),
        ]);
    }
}
