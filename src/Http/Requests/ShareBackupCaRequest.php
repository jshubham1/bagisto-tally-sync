<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class ShareBackupCaRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user CA backup share request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for creating an expiring CA backup download link.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'recipient_email' => ['required', 'email', 'max:191'],
            'ttl_hours' => ['nullable', 'integer', 'min:5', 'max:24'],
            'locale' => ['nullable', 'string', Rule::in(TallyLocale::SUPPORTED)],
        ];
    }
}
