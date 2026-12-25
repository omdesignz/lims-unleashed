<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\InventorySupplierAssessment;
use App\Models\MaintenanceTask;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Support\SupplierPerformance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class SupplierMonitoring
{
    public const GROUPS = [
        'orders' => 'orders', 'deliveries' => 'orders', 'punctuality' => 'orders', 'overdue_lines' => 'orders',
        'tasks' => 'tasks', 'services' => 'tasks', 'failed_calibrations' => 'tasks',
        'cases' => 'cases', 'reported' => 'cases', 'deviations' => 'cases', 'unresolved' => 'cases',
        'items' => 'items',
    ];

    public function __construct(
        private readonly SupplierPerformance $performance,
        private readonly InventoryCatalogueAccess $catalogue,
    ) {}

    private function services(int $lab, ?int $supplier): Builder
    {
        return MaintenanceTask::forLaboratory($lab)->where('executed_by_supplier', true)->whereNotNull('supplier_id')
            ->when($supplier, fn (Builder $q) => $q->where('supplier_id', $supplier));
    }

    private function completed(int $lab, ?int $supplier): Builder
    {
        return $this->services($lab, $supplier)->where('is_executed', true)
            ->whereBetween('previous_date', [today()->subYearNoOverflow()->addDay()->toDateString(), today()->toDateString()]);
    }

    /** @return array<int,array<string,int|null>> */
    public function metrics(int $lab, ?int $supplier = null): array
    {
        $delivery = $this->performance->bySupplier($lab, $supplier);
        $since = today()->subYearNoOverflow()->addDay()->toDateString();
        $tasks = $this->completed($lab, $supplier)
            ->selectRaw("supplier_id, count(*) as services,
                count(*) filter (where calibration_status = 'rejected') as failed_calibrations,
                count(*) filter (where supplier_decision->>'scheduled_on' is not null) as scheduled,
                count(*) filter (where previous_date <= (supplier_decision->>'scheduled_on')::date) as punctual")
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');
        $cases = VAPNonConformity::where('lab_id', $lab)->whereNotNull('qualification_supplier_id')
            ->when($supplier, fn ($q) => $q->where('qualification_supplier_id', $supplier))
            ->selectRaw("qualification_supplier_id, count(*) filter (where status <> 'closed' and verified_at is null) as unresolved,
                count(*) filter (where status <> 'closed' and verified_at is null and severity in ('high','critical')) as serious,
                count(*) filter (where status <> 'closed' and verified_at is null and severity = 'critical') as critical,
                count(*) filter (where reported_at between ? and ?) as cases", [$since, now()->endOfDay()])
            ->groupBy('qualification_supplier_id')->get()->keyBy('qualification_supplier_id');
        $outstanding = $this->performance->lines($lab, $supplier, overdue: true)
            ->selectRaw('i_orders.supplier_id, count(*) as late')->groupBy('i_orders.supplier_id')->pluck('late', 'supplier_id');
        $ids = $supplier ? collect([$supplier]) : collect(array_keys($delivery))->merge($tasks->keys())->merge($cases->keys())->merge($outstanding->keys())->unique();

        return $ids->mapWithKeys(fn (int $id): array => [$id => [
            ...($delivery[$id] ?? ['deliveries' => 0, 'on_time' => 0, 'on_time_rate' => null, 'deviations' => 0, 'rejected_lots' => 0, 'delivery_score' => null, 'quality_score' => null]),
            'overdue_lines' => (int) $outstanding->get($id, 0),
            'services' => (int) ($tasks[$id]->services ?? 0), 'failed_calibrations' => (int) ($tasks[$id]->failed_calibrations ?? 0),
            'scheduled' => (int) ($tasks[$id]->scheduled ?? 0), 'punctual' => (int) ($tasks[$id]->punctual ?? 0),
            'unresolved' => (int) ($cases[$id]->unresolved ?? 0), 'serious' => (int) ($cases[$id]->serious ?? 0),
            'critical' => (int) ($cases[$id]->critical ?? 0), 'cases' => (int) ($cases[$id]->cases ?? 0),
        ]])->all();
    }

    /** Evidence captured by the server, with no case descriptions or financial details.
     * @param array<string,int|null>|null $metrics
     * @return array<string,mixed> */
    public function snapshot(int $lab, InventoryItemSupplier $supplier, ?InventorySupplierAssessment $active, ?array $metrics = null): array
    {
        $cases = VAPNonConformity::where('lab_id', $lab)->where('qualification_supplier_id', $supplier->id)
            ->awaitingVerification()->orderBy('id')->pluck('workflow_revision', 'id');

        return [
            'name' => $supplier->name, 'address' => $supplier->address, 'on' => today()->toDateString(),
            'previous' => $active?->revision(), 'metrics' => $metrics ?? $this->metrics($lab, $supplier->id)[$supplier->id],
            'cases_version' => hash('sha256', $cases->toJson()),
        ];
    }

    private function allowed(User $reader, string $group): bool
    {
        return match ($group) {
            'orders' => $reader->can('view_iorders'),
            'tasks' => $reader->can('view_maintenance_tasks'),
            'cases' => $reader->can('view_occurrences'),
            'items' => $this->catalogue->allowedTypes($reader, 'view') !== [],
            default => false,
        };
    }

    /** @return array<string,Collection> */
    public function activity(int $lab, int $supplier, User $reader): array
    {
        $activity = [];
        foreach (['orders', 'tasks', 'items', 'cases'] as $group) {
            $activity[$group] = $this->allowed($reader, $group)
                ? $this->rows($this->records($lab, $supplier, $reader, $group)->limit($group === 'cases' ? 40 : 20)->get(), $reader, $lab)
                : collect();
        }

        return $activity;
    }

    /** @return array{group:string, records:Collection, page:int, pages:int, total:int} */
    public function details(int $lab, int $supplier, User $reader, string $metric, int $page): array
    {
        $group = self::GROUPS[$metric];
        abort_unless($this->allowed($reader, $group), 403);
        $records = $this->records($lab, $supplier, $reader, $metric)->paginate(15, page: $page);

        return [
            'group' => $group, 'records' => $this->rows($records->getCollection(), $reader, $lab),
            'page' => $records->currentPage(), 'pages' => $records->lastPage(), 'total' => $records->total(),
        ];
    }

    private function records(int $lab, int $supplier, User $reader, string $metric): Builder
    {
        if (in_array($metric, ['deliveries', 'punctuality', 'overdue_lines'], true)) {
            return $this->performance->lines($lab, $supplier, $metric === 'overdue_lines')
                ->select('i_order_details.*')
                ->with(['order:id,reference,seq,order_year,status,supplier_decision', 'item' => fn ($q) => $q->withTrashed()->where('lab_id', $lab)->select('id', 'name', 'code')])
                ->when($metric === 'punctuality', fn (Builder $q) => $q->whereNotNull('expected_date')->orderByRaw('(actual_date > expected_date) desc'))
                ->when($metric === 'overdue_lines', fn (Builder $q) => $q->orderBy('expected_date'), fn (Builder $q) => $q->latest('actual_date'))
                ->latest('i_order_details.id');
        }
        if ($metric === 'orders') {
            return InventoryOrder::forLaboratory($lab)->where('supplier_id', $supplier)->withCount('items')->latest('date')->latest('id');
        }
        if ($metric === 'items') {
            return $this->catalogue->constrain(InventoryItem::forLaboratory($lab), $reader, 'view')
                ->where('supplier_id', $supplier)->orderBy('name')->orderBy('id')->select(['id', 'code', 'name', 'lot']);
        }
        if (self::GROUPS[$metric] === 'tasks') {
            $tasks = $metric === 'tasks' ? $this->services($lab, $supplier) : $this->completed($lab, $supplier);

            return $tasks->when($metric === 'failed_calibrations', fn (Builder $q) => $q->where('calibration_status', 'rejected'))
                ->with(['equipment:id,lab_id,code,name', 'category:id,code'])->orderBy('is_executed')
                ->orderByRaw('coalesce(previous_date, due_date) desc')->latest('id');
        }
        $cases = VAPNonConformity::where('lab_id', $lab);
        if ($metric === 'deviations') {
            $receipts = $this->performance->receiptCases($lab, $supplier)->select('id');
            $old = $this->performance->legacyReceipts($lab, $supplier)->keys();
            $cases->where(fn (Builder $q) => $q->whereIn('id', $receipts)->orWhereIn('id', $old));
        } else {
            $cases->where('qualification_supplier_id', $supplier)
                ->when($metric === 'reported', fn (Builder $q) => $q->whereBetween('reported_at', [today()->subYearNoOverflow()->addDay(), now()->endOfDay()]))
                ->when($metric === 'unresolved', fn (Builder $q) => $q->awaitingVerification());
        }

        return $cases->orderByRaw("(status <> 'closed' and verified_at is null) desc")->latest('reported_at')->latest('id');
    }

    private function rows(Collection $records, User $reader, int $lab): Collection
    {
        return $records->map(fn (InventoryOrderDetail|InventoryOrder|MaintenanceTask|InventoryItem|VAPNonConformity $row): array => match (true) {
            $row instanceof InventoryOrderDetail => [
                'id' => $row->id, 'order_id' => $row->order_id, 'name' => $row->order->reference ?: 'Pedido '.$row->order->seq.'/'.$row->order->order_year,
                'item' => trim($row->item?->code.' · '.$row->item?->name, ' ·'),
                'expected' => $row->expected_date, 'date' => $row->actual_date,
                'punctual' => $row->expected_date ? $row->actual_date && $row->actual_date <= $row->expected_date : null,
                'qualification' => data_get($row->order->supplier_decision, 'assessment.reference'),
                'url' => route('vap-inventory.orders.show', $row->order_id),
            ],
            $row instanceof InventoryOrder => [
                'id' => $row->id, 'name' => $row->reference ?: 'Pedido '.$row->seq.'/'.$row->order_year,
                'status' => $row->status->value, 'date' => $row->date, 'lines' => $row->items_count,
                'qualification' => data_get($row->supplier_decision, 'assessment.reference'),
                'url' => route('vap-inventory.orders.show', $row->id),
            ],
            $row instanceof MaintenanceTask => [
                'id' => $row->id, 'name' => $row->maintenance_task_no.' · '.$row->name,
                'date' => ($row->is_executed ? $row->previous_date : $row->due_date)?->toDateString(),
                'expected' => $row->is_executed ? data_get($row->supplier_decision, 'scheduled_on') : null,
                'completed' => $row->is_executed, 'calibration' => $row->calibration_status,
                'certificate' => $row->calibration_certificate_no, 'url' => route('vap-maintenance.tasks.show', $row),
                'qualification' => data_get($row->supplier_decision, 'assessment.reference'),
                'equipment' => $reader->can('view_iequipments') && $row->equipment?->lab_id === $lab ? [
                    'name' => trim($row->equipment->code.' · '.$row->equipment->name, ' ·'),
                    'url' => route('vap-inventory.items.show', $row->equipment_id),
                ] : null,
            ],
            $row instanceof InventoryItem => [
                'id' => $row->id, 'name' => trim($row->code.' · '.$row->name, ' ·'), 'lot' => $row->lot,
                'url' => route('vap-inventory.items.show', $row),
            ],
            $row instanceof VAPNonConformity => [
                'id' => $row->id, 'number' => $row->nc_number, 'name' => $row->title, 'severity' => $row->severity,
                'date' => $row->reported_at?->toDateString(), 'verified' => (bool) $row->verified_at, 'status' => $row->status,
                'source' => match (true) {
                    ! $row->supplier_order_id && ! $row->supplier_task_id,
                    $row->supplier_order_id && ! $reader->can('view_iorders'),
                    $row->supplier_task_id && (! $reader->can('view_maintenance_tasks') || ! $reader->can('view_iequipments')) => null,
                    default => $row->supplier_link['label'] ?? null,
                },
                'qualification' => $row->supplier_assessment_id ? 'AF-'.$row->supplier_assessment_id : null,
                'url' => route('vap_non_conformities.show', $row),
            ],
        });
    }
}
