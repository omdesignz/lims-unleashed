<?php

namespace App\Services;

use App\Models\CalibrationTraceIssue;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryItemWarehouse;
use App\Models\ReagentConsumption;
use App\Models\ReferenceMaterialCertificate;
use App\Models\User;
use App\Support\InventoryQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ReferenceMaterialRegister
{
    public const MONITOR_EXPIRY = "LEAST(i_inventory_batches.expiry_date, product.reagent_expiry_date, CASE WHEN cert.decision IN ('pending', 'approved') THEN cert.expires_on END)";

    /** @param Builder<InventoryBatch> $query
     * @return Builder<InventoryBatch> */
    public static function withDocument(Builder $query): Builder
    {
        return $query->leftJoin('reference_material_certificates as cert', function (JoinClause $join): void {
            $join->on('cert.id', 'i_inventory_batches.material_certificate_id')->on('cert.lab_id', 'i_inventory_batches.lab_id');
        });
    }

    /** Match the document on the original receipt, including its earlier versions and transferred stock. */
    public static function matchingVersions(string $pattern): QueryBuilder
    {
        return DB::table('reference_material_certificates as versions')
            ->whereColumn('versions.lab_id', 'i_inventory_batches.lab_id')
            ->whereRaw('versions.batch_id = COALESCE(i_inventory_batches.root_batch_id, i_inventory_batches.id)')
            ->where(fn (QueryBuilder $versions): QueryBuilder => $versions->whereLike('versions.number', $pattern)
                ->orWhereLike('versions.producer', $pattern)->orWhereLike('versions.matrix', $pattern)
                ->orWhereRaw("CONCAT('MR-', versions.batch_id, '-V', versions.version) ILIKE ?", [$pattern]));
    }

    public function __construct(private readonly InventoryLotRegister $lots) {}

    public static function reviewer(User $user): bool
    {
        return ReagentRegister::readable($user) && $user->can('view_calibrations') && $user->can('approve_calibrations');
    }

    public static function independent(User $user, ReferenceMaterialCertificate $certificate): bool
    {
        return $certificate->created_by_id === $user->id && app(LaboratoryWorkflowOwnership::class)
            ->eligibleUsers($certificate->lab_id)->whereKeyNot($user->id)->with(['roles', 'permissions'])->get()->contains(self::reviewer(...));
    }

    /** @param array<string,mixed> $context */
    public static function canIdentify(array $context): bool
    {
        $lot = $context['root'];

        return ! $lot->is_reference_material && ! $lot->inventory->item->trashed() && ! $lot->inventory->warehouse->trashed()
            && ! $lot->preparation && ! $lot->opened_on && $lot->received_date && $lot->received_date->lte(today())
            && $lot->inventory->item->canIdentifyReference() && ! data_get($lot->quality_log, '0.internal_number')
            && $context['family']->count() === 1 && $lot->release_state !== 'withdrawn'
            && InventoryQuantity::compare($lot->qty_remaining, 0) > 0 && $lot->qty_remaining === $lot->qty_received
            && ! $lot->consumptions()->exists() && ! InventoryItemTransfer::where('lab_id', $lot->lab_id)->where('batch_id', $lot->id)->exists();
    }

    /** @param array<string,mixed> $context */
    public static function canSubmit(array $context, ?ReferenceMaterialCertificate $current): bool
    {
        $lot = $context['lot'];

        $expiry = InventoryAvailability::expiry($lot->inventory->item, $lot);

        return (! $expiry || $expiry >= today()->toDateString()) && $lot->release_state === 'held' && ! $lot->inventory->item->trashed() && ! $lot->inventory->warehouse->trashed()
            && in_array($current?->decision, [null, 'returned', 'withdrawn'], true)
            && $context['family']->contains(fn (InventoryBatch $part): bool => InventoryQuantity::compare($part->qty_remaining, 0) > 0);
    }

    public static function releaseBlock(InventoryBatch $root): ?string
    {
        $certificate = $root->materialCertificate;
        if (! $certificate || $certificate->batch_id !== $root->id || $certificate->lab_id !== $root->lab_id || $certificate->decision !== 'approved') {
            return 'É necessária a verificação do certificado deste lote antes da libertação.';
        }
        if ($certificate->expires_on->lt(today()) || ! $root->expiry_date || $root->expiry_date->gt($certificate->expires_on)) {
            return 'Confirme a validade do lote e do certificado antes da libertação.';
        }

        return self::traceBlock($root);
    }

    /** Later calendar expiry alone does not invalidate a documented earlier use. */
    public static function traceBlock(InventoryBatch $root): ?string
    {
        $certificate = $root->materialCertificate;
        if (! $certificate || $certificate->decision !== 'approved') {
            return 'O certificado já não está verificado.';
        }
        if (CalibrationTraceIssue::where('lab_id', $root->lab_id)->whereJsonContains('affected->materials', $root->id)->where(fn (Builder $q) => $q->whereNull('verified_at')
            ->orWhere(fn (Builder $i) => $i->whereNotNull('non_conformity_id')->whereDoesntHave('nonConformity',
                fn (Builder $nc) => $nc->whereNotNull('verified_at'))))->exists()) {
            return 'Conclua a investigação de rastreabilidade e a verificação de eficácia antes de libertar o material.';
        }
        $ids = array_column($certificate->chain_snapshot, 'id');
        if ($ids && array_intersect($ids, CalibrationTraceability::blocked($root->lab_id))) {
            return 'Uma referência de calibração está suspensa ou foi retirada. Confirme a cadeia antes de libertar o material.';
        }

        return null;
    }

    /** @return array{preparations:int,controls:?int} */
    private static function exposure(InventoryBatch $root, User $reader): array
    {
        $affected = ReagentTraceability::affected($root->lab_id, [$root->id]);

        return [
            'preparations' => count($affected) - 1,
            'controls' => $reader->can('view_samples') ? ReagentTraceability::uses($root->lab_id, $affected)
                ->whereNotNull('sample_entry_id')->distinct()->count('sample_entry_id') : null,
        ];
    }

    /** @param array<string,mixed> $context
     * @return array<string,mixed>|null */
    public static function dossier(array $context, User $reader): ?array
    {
        $root = $context['root'];
        if (! $root->is_reference_material || ! ReagentRegister::readable($reader)) {
            return null;
        }
        $lab = $root->lab_id;
        $trace = $reader->can('view_calibrations');
        $records = ReferenceMaterialCertificate::where('lab_id', $lab)->where('batch_id', $root->id)
            ->with(['author:id,name', 'reviewer:id,name'])->latest('version')->get();
        $current = $records->first();
        $root->setRelation('materialCertificate', $current);
        $writable = ! session()->has('impersonate');
        $manage = $writable && $reader->can('edit_inventory');
        $review = $writable && self::reviewer($reader);
        $waiting = $current?->decision === 'pending';
        $independent = $review && $waiting && self::independent($reader, $current);
        $blocked = $trace && $records->contains(fn ($record): bool => (bool) $record->chain_snapshot) ? CalibrationTraceability::blocked($lab) : [];
        $uses = ReagentConsumption::forLaboratory($lab)->unreversed()->whereIn('material_certificate_id', $records->modelKeys())
            ->groupBy('material_certificate_id')->selectRaw('material_certificate_id, COUNT(*) AS uses, SUM(quantity_used) AS consumed')
            ->get()->keyBy('material_certificate_id');

        return [
            'methods' => MethodValidationEvidence::related($reader, $lab, 'material', $root->id),
            'lab' => $lab, 'checks' => ReferenceMaterialCertificate::CHECKS, 'trace' => $trace,
            'exposure' => $review && $current?->decision === 'approved' ? self::exposure($root, $reader) : null,
            'submit' => $manage && self::canSubmit($context, $current), 'independent' => $independent,
            'review' => $review && $waiting && ! $independent, 'withdraw' => $review && $current?->decision === 'approved',
            'canRelease' => $manage && ! $context['block'] && ! $context['cases']->contains(fn ($case): bool => $case->status !== 'closed')
                && $context['lot']->release_state === 'held',
            'releaseBlock' => $context['lot']->release_state === 'held' ? self::releaseBlock($root) : null,
            'incidents' => $trace ? ReagentTraceability::incidents($root) : [],
            'versions' => $records->map(fn (ReferenceMaterialCertificate $record): array => [
                ...$record->identity(), ...$record->only(['traceability', 'properties', 'evidence_reference', 'storage', 'intended_use', 'matrix',
                    'producer_lot', 'checks', 'review_note', 'decision', 'withdrawal']),
                'reference' => $record->reference(), 'label' => ReferenceMaterialCertificate::DECISIONS[$record->decision],
                'issued_on' => $record->issued_on->toDateString(), 'expires_on' => $record->expires_on->toDateString(),
                'submitted' => $record->created_at->toIso8601String(), 'author' => $record->author?->name,
                'reviewed' => $record->reviewed_at?->toIso8601String(), 'reviewer' => $record->reviewer?->name,
                'uses' => $uses->get($record->id)?->uses ?? 0, 'consumed' => $uses->get($record->id)?->consumed ?? '0',
                'files' => collect($record->files)->map(fn (array $file): array => [
                    'name' => $file['name'], 'url' => route('vap-inventory.reference-materials.file', [$root->id, $record->id, $file['id']]),
                ]),
                'references' => $trace ? collect($record->chain_snapshot)->map(fn (array $row): array => [
                    'id' => $row['id'], 'code' => $row['code'], 'number' => $row['number'], 'used_on' => $row['used_on'],
                    'blocked' => in_array($row['id'], $blocked, true),
                    'chain' => collect($row['chain'])->pluck('number')->filter()->unique()->values(),
                    'url' => route('calibration.standards.show', ['standard' => $row['chain'][0]['standard_id'], 'certificate' => $row['id']]),
                ])->values() : [],
            ])->values(),
        ];
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed> */
    public function index(int $lab, User $actor, array $filters): array
    {
        $today = today()->toDateString();
        $soon = today()->addDays(30)->toDateString();
        $expiry = self::MONITOR_EXPIRY;
        $query = self::withDocument($this->lots->filtered($lab, $actor, [...$filters, 'materials' => true]))
            ->where('is_reference_material', true);
        $summary = (array) (clone $query)->where('qty_remaining', '>', 0)->toBase()->selectRaw("COUNT(*) AS active,
            COUNT(*) FILTER (WHERE cert.id IS NULL OR cert.decision IN ('returned','withdrawn')) AS missing,
            COUNT(*) FILTER (WHERE cert.decision = 'pending') AS pending,
            COUNT(*) FILTER (WHERE cert.decision = 'approved' AND release_state = 'held') AS held,
            COUNT(*) FILTER (WHERE $expiry < ?) AS expired,
            COUNT(*) FILTER (WHERE $expiry BETWEEN ? AND ?) AS soon", [$today, $today, $soon])->first();
        $state = $filters['state'] ?? (filled($filters['search'] ?? null) ? 'all' : 'active');
        if ($state !== 'all') {
            $query->where('qty_remaining', $state === 'empty' ? '=' : '>', 0);
        }
        match ($state) {
            'missing' => $query->where(fn (Builder $q) => $q->whereNull('cert.id')->orWhereIn('cert.decision', ['returned', 'withdrawn'])),
            'pending' => $query->where('cert.decision', 'pending'),
            'held' => $query->where('cert.decision', 'approved')->where('release_state', 'held'),
            'expired' => $query->whereRaw("$expiry < ?", [$today]),
            'soon' => $query->whereRaw("$expiry BETWEEN ? AND ?", [$today, $soon]),
            'released' => $query->where('release_state', 'released')->whereRaw("$expiry >= ?", [$today]),
            default => null,
        };
        $search = trim($filters['search'] ?? '');
        $query->select('i_inventory_batches.*')->selectRaw("$expiry AS monitor_expiry");
        if ($search !== '' && ! preg_match('/^BATCH:\d+$/i', $search)) {
            $query->selectSub(self::matchingVersions('%'.addcslashes($search, '%_\\').'%')
                ->select('versions.version')->latest('versions.version')->limit(1), 'matching_version');
        }
        $lots = $query->with([...InventoryLotRegister::relations(), 'materialCertificate:id,number,producer,kind,decision,expires_on,version'])
            ->withCount(['consumptions as uses' => fn (Builder $q) => $q->forLaboratory($lab)->unreversed()])
            ->orderByRaw("CASE WHEN qty_remaining = 0 THEN 4 WHEN $expiry < ? THEN 0
                WHEN cert.decision = 'pending' THEN 1 WHEN release_state = 'held' THEN 2 ELSE 3 END", [$today])
            ->orderByRaw("$expiry ASC NULLS LAST")->orderByDesc('i_inventory_batches.id')
            ->paginate(25)->withQueryString()->through(fn (InventoryBatch $lot): array => [
                ...InventoryLotRegister::row($lot), 'monitor_expiry' => $lot->monitor_expiry, 'uses' => $lot->uses,
                'previous' => ($lot->matching_version ?? null) && $lot->matching_version !== $lot->materialCertificate?->version ? [
                    'version' => $lot->matching_version, 'url' => ReferenceMaterialCertificate::versionUrl($lot->id, $lot->matching_version),
                ] : null,
                'certificate' => $lot->materialCertificate ? [
                    ...$lot->materialCertificate->identity(), 'decision' => $lot->materialCertificate->decision,
                    'expiry' => $lot->materialCertificate->expires_on->toDateString(),
                ] : null,
            ]);

        return [
            'lots' => $lots, 'summary' => $summary, 'filters' => [...$filters, 'state' => $state], 'today' => $today,
            'selectedItem' => empty($filters['item']) ? null : InventoryItem::withTrashed()->forLaboratory($lab)
                ->whereHas('category', fn (Builder $q) => $q->withTrashed()->where('inventory_type', 'material'))
                ->findOrFail($filters['item'], ['id', 'name', 'deleted_at']),
            'warehouses' => InventoryItemWarehouse::where('lab_id', $lab)->orderBy('name')->get(['id', 'name']),
            'contextLabId' => $lab, 'canCreate' => $actor->can('add_iitems') && ! session()->has('impersonate'),
            'canReceive' => $actor->can('view_iorders') && $actor->can('edit_iorders') && ! session()->has('impersonate'), 'canManage' => $actor->can('edit_inventory') && ! session()->has('impersonate'),
            'canTrace' => $actor->can('view_calibrations'),
        ];
    }

    /** @param list<int> $references
     * @return Collection<int,object> */
    public static function referenceUses(int $lab, array $references): Collection
    {
        return DB::table('calibration_trace_uses as u')->join('reference_material_certificates as c', 'c.id', '=', 'u.material_certificate_id')
            ->where('u.lab_id', $lab)->where('c.lab_id', $lab)->whereIn('u.reference_id', $references)
            ->get(['u.reference_id', 'u.used_on', 'c.batch_id', 'c.number', 'c.version']);
    }

    /** @param list<int> $roots
     * @return Collection<int,array<string,mixed>> */
    public static function cards(int $lab, array $roots): Collection
    {
        return InventoryBatch::where('lab_id', $lab)->where('is_reference_material', true)->whereKey($roots)
            ->with(['inventory.item' => fn ($q) => $q->withTrashed()])->get()->map(fn (InventoryBatch $lot): array => [
                'id' => $lot->id, 'name' => $lot->inventory->item->name, 'code' => $lot->batch_number,
                'url' => route('vap-inventory.lots.show', $lot->id),
            ]);
    }
}
