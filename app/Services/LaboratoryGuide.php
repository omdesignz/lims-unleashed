<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\ReportStudioTemplate;
use App\Models\ResponsibilityMatrixEntry;
use App\Models\UncertaintySource;
use App\Models\User;
use App\Models\VAPFile;
use App\Settings\GeneralSettings;
use App\Support\DocumentSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LaboratoryGuide
{
    public function __construct(private readonly InventoryCatalogueAccess $catalogue) {}

    /** @return array<string, list<string>> */
    private function paths(User $user): array
    {
        $paths = ['start' => ['laboratory', 'account', 'alerts', 'today']];
        if ($user->can('view_activity_log')) {
            $paths['quality'] = ['competence', 'equipment', 'documents', 'responsibility', 'uncertainty'];
        }

        if ($this->catalogue->any($user, 'view')) {
            $paths['inventory'] = ['stock'];
        }

        foreach ([
            'samples' => [
                'intake' => ['view_samples', 'add_samples'], 'queue' => 'view_samples', 'bench' => 'view_analysis',
                'release' => 'view_quality_certificates', 'deviations' => 'view_occurrences',
            ],
            'inventory' => [
                'requests' => 'view_iorders', 'orders' => 'view_iorders',
                'transfers' => 'view_itransfers', 'suppliers' => 'view_isuppliers',
            ],
            'commercial' => [
                'customers' => 'view_customers', 'proposals' => 'view_proposals', 'quotes' => 'view_quotes',
                'invoices' => 'view_invoices', 'receipts' => 'view_receipts', 'credits' => 'view_credit_notes',
            ],
            'admin' => [
                'identity' => 'view_settings', 'team' => 'view_users', 'signing' => 'view_settings', 'recovery' => 'view_settings',
            ],
        ] as $path => $steps) {
            foreach ($steps as $step => $ability) {
                if ($user->can($ability)) {
                    $paths[$path][] = $step;
                }
            }
        }

        if ($user->hasRole('admin')) {
            $paths['admin'][] = 'templates';
        }

        return $paths;
    }

    /**
     * Guide progress belongs to the membership. It never represents a qualification.
     *
     * @return array{int, array{revision: int, path: string, step: ?string, seen: array<string, list<string>>, dismissed: bool}}
     */
    private function savedProgress(User $user, int $labId, bool $forUpdate = false): array
    {
        $membershipId = DB::table('lab_user')->where('lab_id', $labId)->where('user_id', $user->id)
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())->value('id');
        abort_unless($membershipId, 403);
        $saved = DB::table('laboratory_guide_progress')->where('membership_id', $membershipId)->value('progress');

        return [$membershipId, json_decode($saved ?? '{}', true, flags: JSON_THROW_ON_ERROR) + [
            'revision' => 0, 'path' => 'start', 'step' => 'laboratory', 'seen' => [], 'dismissed' => false,
        ]];
    }

    /** @return array{paths: array<string, list<string>>, guide: array<string, mixed>} */
    public function overview(User $user, int $labId): array
    {
        [, $state] = $this->savedProgress($user, $labId);
        $paths = $this->paths($user);
        $state['seen'] = array_intersect_key($state['seen'], $paths);
        $state['total'] = $state['read'] = 0;
        foreach ($paths as $key => $steps) {
            $state['total'] += count($steps);
            if (isset($state['seen'][$key])) {
                $state['seen'][$key] = array_values(array_intersect($state['seen'][$key], $steps));
                $state['read'] += count($state['seen'][$key]);
            }
        }
        $path = isset($paths[$state['path']]) ? $state['path'] : 'start';
        $state['path'] = $path;
        if (! in_array($state['step'], $paths[$path], true)) {
            $state['step'] = array_values(array_diff($paths[$path], $state['seen'][$path] ?? []))[0] ?? null;
        }

        return ['paths' => $paths, 'guide' => $state];
    }

    /** @param array{operation: string, revision: int, path?: string, step?: ?string} $change */
    public function update(User $user, int $labId, array $change): void
    {
        [$membershipId, $state] = $this->savedProgress($user, $labId, forUpdate: true);
        if ($state['revision'] !== (int) $change['revision']) {
            throw ValidationException::withMessages(['revision' => 'O guia mudou noutra janela. Recarregue a página para continuar.']);
        }

        $operation = $change['operation'];
        $state['dismissed'] = $operation === 'pause';
        if (! $state['dismissed']) {
            $path = $change['path'];
            $steps = $this->paths($user)[$path] ?? [];
            $step = $change['step'] ?? null;
            if (! $steps || ($step !== null && ! in_array($step, $steps, true))) {
                throw ValidationException::withMessages(['path' => 'Este passo já não está disponível. Reabra o guia.']);
            }

            $seen = array_intersect($steps, $state['seen'][$path] ?? []);
            if ($operation === 'restart') {
                $seen = [];
            } elseif ($operation === 'review') {
                $seen[] = $step;
            }
            $state['path'] = $path;
            $state['seen'][$path] = array_values(array_unique($seen));
            $state['step'] = $operation === 'select' && $step !== null
                ? $step : (array_values(array_diff($steps, $seen))[0] ?? null);
        }

        $state['revision']++;
        DB::table('laboratory_guide_progress')->upsert([
            'membership_id' => $membershipId, 'progress' => json_encode($state, JSON_THROW_ON_ERROR),
        ], ['membership_id'], ['progress']);

    }

    /** @return array<string, int|bool>|null */
    public function setupStatus(?string $step, int $labId): ?array
    {
        if ($step === 'team') {
            $people = User::where('is_active', true)->whereIn('id', DB::table('lab_user')->where('lab_id', $labId)->select('user_id'))
                ->selectRaw('COUNT(*) AS active, COUNT(email_verified_at) AS verified')->first();

            return ['active' => (int) $people->active, 'verified' => (int) $people->verified];
        }
        if ($step === 'templates') {
            return ['defaults' => ReportStudioTemplate::active()->where('is_default', true)->distinct()->count('studio_type')];
        }
        if (! in_array($step, ['identity', 'signing'], true)) {
            return null;
        }
        $settings = app(GeneralSettings::class);
        if ($step === 'signing') {
            return ['verified' => app(DocumentSignature::class)->ready($settings->app_private_key, $settings->app_public_key)];
        }

        return [
            'laboratory' => filled($settings->app_client_lab_name),
            'address' => filled($settings->app_client_lab_address),
            'director' => filled($settings->app_client_lab_director),
            'email' => filled($settings->app_client_email),
        ];
    }

    /** @return array<string, int> */
    public function coverage(int $labId): array
    {
        $staff = User::query()->where('is_active', true)
            ->whereIn('id', DB::table('lab_user')->where('lab_id', $labId)->select('user_id'));
        $staffCount = (clone $staff)->count();
        $qualified = $staff->whereHas('personnelQualifications', fn ($query) => $query
            ->where('lab_id', $labId)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('authorized_from')->orWhereDate('authorized_from', '<=', today()))
            ->where(fn ($query) => $query->whereNull('authorized_until')->orWhereDate('authorized_until', '>=', today())))
            ->count();
        $documents = VAPFile::query()->catalogue()->where('lab_id', $labId)->where('type', 'file')
            ->where('archived', false)->whereNull('obsolete_at')->where('catalogue_is_controlled', true);

        return [
            'active_staff' => $staffCount,
            'staff_with_valid_qualification' => $qualified,
            'staff_without_valid_qualification' => $staffCount - $qualified,
            'equipment_records' => InventoryItem::forLaboratory($labId)->equipment()->count(),
            'controlled_documents' => (clone $documents)->count(),
            'effective_controlled_documents' => $documents->where(fn ($query) => $query->issued()
                ->orWhere(fn ($legacy) => $legacy->doesntHave('versions')->whereIn('status', ['approved', 'effective'])
                    ->where('approved_at', '<=', now())->where('effective_at', '<=', now())))->count(),
            'responsibility_assignments' => ResponsibilityMatrixEntry::query()->where('lab_id', $labId)->inForce()->count(),
            'uncertainty_sources' => UncertaintySource::query()->where('lab_id', $labId)->where('is_active', true)->count(),
        ];
    }
}
