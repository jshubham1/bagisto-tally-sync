<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class ConvertQuotationRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user quotation conversion request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for one-click conversion into Sales Order or Sales Invoice.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target' => ['required', 'string', Rule::in(['sales_order', 'sales'])],
            'voucher_date' => ['nullable', 'date_format:Y-m-d'],
            'posting_mode' => ['nullable', 'string', Rule::in(['optional', 'regular'])],
            'place_of_supply' => ['nullable', 'string', 'max:80'],
            'narration' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Normalize empty string fields into null before validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'voucher_date' => InputNormalizer::nullableDate($this->input('voucher_date')),
            'place_of_supply' => InputNormalizer::nullableString($this->input('place_of_supply'), 80),
            'narration' => InputNormalizer::nullableString($this->input('narration'), 1000),
        ]);
    }
}
