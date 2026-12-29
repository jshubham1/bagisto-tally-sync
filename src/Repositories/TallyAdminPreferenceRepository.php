<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyAdminPreference as TallyAdminPreferenceContract;
use OpenTally\BagistoTallySync\Models\TallyAdminPreference;
use Webkul\Core\Eloquent\Repository;

class TallyAdminPreferenceRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyAdminPreferenceContract::class;
    }

    /**
     * Find the preference row for a given admin user, if present.
     */
    public function findForAdmin(int $adminId): ?TallyAdminPreference
    {
        return $this->model
            ->newQuery()
            ->where('admin_id', $adminId)
            ->first();
    }

    /**
     * Upsert the preference row for an admin user and return the persisted record.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertForAdmin(int $adminId, array $attributes): TallyAdminPreference
    {
        $now = now();

        $defaults = [
            'admin_id' => $adminId,
            'ui_locale' => $attributes['ui_locale'] ?? 'en',
            'whatsapp_template_locale' => $attributes['whatsapp_template_locale'] ?? 'hi_Latn',
            'default_company_id' => $attributes['default_company_id'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $updateColumns = array_values(array_intersect(
            array_keys($attributes),
            ['ui_locale', 'whatsapp_template_locale', 'default_company_id']
        ));

        $updateColumns[] = 'updated_at';

        $this->model->newQuery()->upsert([$defaults], ['admin_id'], $updateColumns);

        return $this->findForAdmin($adminId);
    }
}
