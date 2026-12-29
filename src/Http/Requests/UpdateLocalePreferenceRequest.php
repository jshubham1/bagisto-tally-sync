<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class UpdateLocalePreferenceRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user locale switch request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for updating Tally Sync UI or WhatsApp template locale.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ui_locale' => ['required', 'string', Rule::in(TallyLocale::SUPPORTED)],
            'whatsapp_template_locale' => ['nullable', 'string', Rule::in(TallyLocale::SUPPORTED)],
        ];
    }
}
