<?php

namespace OpenTally\BagistoTallySync\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamAccessRequest extends FormRequest
{
    /**
     * Authorize the authenticated admin user team access update request.
     */
    public function authorize(): bool
    {
        return auth()->guard('admin')->check();
    }

    /**
     * Define validation rules for assigning company-scoped RBAC presets or custom permissions.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['nullable', 'integer', 'min:1'],
            'admin_id' => ['required', 'integer', 'min:1'],
            'role_preset' => ['required', 'string', Rule::in(['owner', 'accountant', 'sales_staff', 'viewer', 'custom'])],
            'can_view_pnl' => ['sometimes', 'boolean'],
            'can_view_balance_sheet' => ['sometimes', 'boolean'],
            'can_view_trial_balance' => ['sometimes', 'boolean'],
            'can_view_purchase_cost' => ['sometimes', 'boolean'],
            'can_view_cash_bank' => ['sometimes', 'boolean'],
            'can_manage_backups' => ['sometimes', 'boolean'],
            'can_approve_vouchers' => ['sometimes', 'boolean'],
            'voucher_permissions_json' => ['nullable', 'array'],
            'allowed_ledger_groups_json' => ['nullable', 'array'],
            'allowed_ledger_groups_json.*' => ['nullable', 'string', 'max:191'],
            'allowed_stock_groups_json' => ['nullable', 'array'],
            'allowed_stock_groups_json.*' => ['nullable', 'string', 'max:191'],
        ];
    }

    /**
     * Normalize optional comma-separated group restrictions into clean string arrays.
     */
    protected function prepareForValidation(): void
    {
        foreach (['allowed_ledger_groups_json', 'allowed_stock_groups_json'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $parts = array_values(array_filter(
                    array_map('trim', explode(',', $value)),
                    static fn (string $entry): bool => $entry !== ''
                ));

                $this->merge([$field => $parts === [] ? null : $parts]);
            }
        }
    }
}
