<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Http\Requests\CompanyRegisterRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;

class CompanyRegisterController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
    ) {}

    /**
     * Register or update a Tally company and auto-seed owner access for the pairing admin.
     */
    public function store(CompanyRegisterRequest $request): JsonResponse
    {
        /** @var TallyAgent $agent */
        $agent = $request->attributes->get('tally_agent');

        $validated = $request->validated();

        $companyGuid = (string) $validated['company_guid'];

        $companyNumber = (string) ($validated['company_number'] ?? '');

        $booksFrom = (string) $validated['books_from'];

        $identityHash = hash('sha256', "{$companyGuid}|{$companyNumber}|{$booksFrom}");

        /** @var TallyCompany $company */
        $company = DB::transaction(function () use ($agent, $validated, $identityHash, $companyGuid, $companyNumber, $booksFrom): TallyCompany {
            $now = now();

            DB::table('tally_companies')->upsert(
                [
                    [
                        'tally_agent_id' => $agent->id,
                        'identity_hash' => $identityHash,
                        'company_guid' => $companyGuid,
                        'company_number' => $companyNumber,
                        'name' => (string) $validated['name'],
                        'formal_name' => $validated['formal_name'] ?? null,
                        'gstin' => $validated['gstin'] ?? null,
                        'state_name' => $validated['state_name'] ?? null,
                        'books_from' => $booksFrom,
                        'starting_from' => $validated['starting_from'] ?? null,
                        'ending_at' => $validated['ending_at'] ?? null,
                        'last_voucher_date' => $validated['last_voucher_date'] ?? null,
                        'is_edit_log_enabled' => (bool) ($validated['is_edit_log_enabled'] ?? false),
                        'write_policy_json' => json_encode(config('tally-sync.default_write_policy', [])),
                        'backup_policy_json' => json_encode(config('tally-sync.default_backup_policy', [])),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                ],
                ['identity_hash'],
                [
                    'tally_agent_id',
                    'name',
                    'formal_name',
                    'gstin',
                    'state_name',
                    'starting_from',
                    'ending_at',
                    'last_voucher_date',
                    'is_edit_log_enabled',
                    'updated_at',
                ]
            );

            $resolved = $this->companyRepository->findByIdentityHash($identityHash);

            $settings = is_array($resolved->settings_json) ? $resolved->settings_json : [];

            $settingsChanged = false;

            if (
                array_key_exists('source_port', $validated)
                && $validated['source_port'] !== null
            ) {
                $settings['source_port'] = (int) $validated['source_port'];
                $settingsChanged = true;
            }

            if (
                array_key_exists('source_label', $validated)
                && $validated['source_label'] !== null
            ) {
                $settings['source_label'] = (string) $validated['source_label'];
                $settingsChanged = true;
            }

            if ($settingsChanged) {
                $resolved = $this->companyRepository->update([
                    'settings_json' => $settings,
                ], (int) $resolved->id);
            }

            if ($agent->created_by_admin_id !== null) {
                $this->accessRepository->seedOwnerAccess((int) $resolved->id, (int) $agent->created_by_admin_id);
            }

            return $resolved;
        });

        return response()->json([
            'tally_company_id' => (int) $company->id,
            'identity_hash' => $company->identity_hash,
            'company_guid' => $company->company_guid,
            'company_number' => $company->company_number,
            'name' => $company->name,
            'books_from' => $company->books_from?->format('Y-m-d'),
            'sync_enabled' => (bool) $company->sync_enabled,
            'is_sandbox' => (bool) $company->is_sandbox,
            'book_mode' => $company->bookMode(),
            'source_port' => $company->sourcePort(),
            'source_label' => $company->sourceLabel(),
            'last_master_alter_id' => (int) $company->last_master_alter_id,
            'last_voucher_alter_id' => (int) $company->last_voucher_alter_id,
            'min_writable_date' => $company->min_writable_date?->format('Y-m-d'),
            'write_policy' => $company->write_policy_json ?? config('tally-sync.default_write_policy', []),
            'backup_policy' => $company->backup_policy_json ?? config('tally-sync.default_backup_policy', []),
        ], 200);
    }
}
