<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryOrder;
use App\Models\InventorySupplierAssessment;
use App\Models\MaintenanceTask;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Support\EquipmentStatus;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SupplierConnections
{
    public const SOURCES = ['supplier', 'supplier_order', 'supplier_task'];

    public static function url(int $supplier, ?int $assessment = null): string
    {
        return route('supplier-assessments.show', ['supplier' => $supplier, 'assessment' => $assessment]);
    }

    public static function revision(int $lab, InventoryItemSupplier $supplier, ?InventorySupplierAssessment $active): string
    {
        return hash('sha256', json_encode([$lab, $supplier->id, $supplier->name, $supplier->address, $active?->revision()], JSON_THROW_ON_ERROR));
    }

    public static function receipt(InventoryOrder $order, User $actor, VAPNonConformity $case): void
    {
        if (! $order->supplier_id) {
            return;
        }
        $case->qualification_supplier_id = $order->supplier_id;
        $case->supplier_order_id = $order->id;
        $case->supplier_assessment_id = data_get($order->supplier_decision, 'assessment.id');
        $case->supplier_link = [
            'kind' => 'receipt', 'label' => $order->reference ?: 'Pedido '.$order->seq.'/'.$order->order_year,
            'by' => $actor->name, 'user_id' => $actor->id, 'at' => now()->toIso8601String(),
        ];
    }

    public static function authorizeSource(User $actor, string $kind): void
    {
        abort_unless(in_array($kind, self::SOURCES, true), 404);
        abort_unless(! session()->has('impersonate') && $actor->can('view_isuppliers') && $actor->can('view_occurrences') && $actor->can('add_occurrences'), 403);
        abort_if($kind === 'supplier_order' && ! $actor->can('view_iorders'), 403);
        abort_if($kind === 'supplier_task' && (! $actor->can('view_maintenance_tasks') || ! $actor->can('view_iequipments')), 403);
    }

    /** @return array<string,mixed> */
    private function source(User $actor, int $lab, string $kind, int $id, bool $lock): array
    {
        self::authorizeSource($actor, $kind);
        $order = $task = $equipment = null;
        $label = null;
        $supplierId = $id;
        if ($kind === 'supplier_order') {
            $order = InventoryOrder::forLaboratory($lab)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
            $supplierId = $order->supplier_id;
            $label = $order->reference ?: 'Pedido '.$order->seq.'/'.$order->order_year;
        } elseif ($kind === 'supplier_task') {
            $task = MaintenanceTask::forLaboratory($lab)->where('executed_by_supplier', true)
                ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
            $supplierId = $task->supplier_id;
            $item = InventoryItem::forLaboratory($lab)->equipment()->with('equipmentControl')
                ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($task->equipment_id);
            abort_if($item->equipmentControl && $item->equipmentControl->lab_id !== $lab, 404);
            $equipment = ['id' => $item->id, 'revision' => EquipmentStatus::revision($item, $item->equipmentControl),
                'name' => trim($item->code.' · '.$item->name, ' ·')];
            $label = $task->maintenance_task_no.' · '.$task->name;
        }
        abort_unless($supplierId, 404);
        $supplier = InventoryItemSupplier::when($kind !== 'supplier', fn ($q) => $q->withTrashed())
            ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($supplierId);
        $active = InventorySupplierAssessment::current($lab)->where('inventory_item_supplier_id', $supplier->id)->first();
        $assessment = $kind === 'supplier' ? $active?->id : data_get(($task ?? $order)?->supplier_decision, 'assessment.id');
        $version = [self::revision($lab, $supplier, $active), $kind, $id, $task?->revision(), $equipment, $order?->getRawOriginal()];
        $revision = hash('sha256', json_encode($version, JSON_THROW_ON_ERROR));

        return compact('supplier', 'active', 'order', 'task', 'equipment', 'label', 'assessment', 'revision');
    }

    /** @return array<string,mixed> */
    public function draft(User $actor, int $lab, string $kind, int $id): array
    {
        $data = $this->source($actor, $lab, $kind, $id, false);
        $supplier = $data['supplier'];
        $evaluation = $data['active'];
        $task = $data['task'];
        $label = $data['label'] ?: $supplier->name;

        return [
            'title' => Str::limit('Desvio no fornecimento · '.$label, 255, ''),
            'description' => implode("\n", array_filter([
                'Fornecedor · '.$supplier->name, $data['label'],
                $task?->calibration_certificate_no, $task?->result,
                $kind === 'supplier' ? $evaluation?->gaps : null,
            ])),
            'severity' => $task?->calibration_status === 'rejected' || in_array($evaluation?->risk_level, ['high', 'critical'], true) ? 'high' : 'medium',
            'category' => 'quality', 'occurrence_area' => 'Fornecedores', 'reported_at' => now()->toIso8601String(),
            'equipment_id' => isset($data['equipment']) ? Str::limit($data['equipment']['name'], 255, '') : null,
            'batch_number' => $data['order']?->reference,
            'source' => ['kind' => $kind, 'id' => $id, 'revision' => $data['revision'], 'label' => $label,
                'url' => self::url($supplier->id, $data['assessment'])],
        ];
    }

    /** @param array<string,mixed> $source */
    public function attach(User $actor, VAPNonConformity $case, array $source): void
    {
        $data = $this->source($actor, $case->lab_id, $source['kind'], (int) $source['id'], true);
        if (! hash_equals($data['revision'], $source['revision'])) {
            throw ValidationException::withMessages(['source' => 'O fornecimento mudou. Volte à ficha do fornecedor e confirme os dados.']);
        }
        $case->qualification_supplier_id = $data['supplier']->id;
        $case->supplier_assessment_id = $data['assessment'];
        $case->supplier_order_id = $data['order']?->id;
        $case->supplier_task_id = $data['task']?->id;
        $case->supplier_link = ['kind' => $source['kind'], 'label' => $data['label'] ?? $data['active']?->reference(),
            'user_id' => $actor->id, 'by' => $actor->name, 'at' => now()->toIso8601String()];
        abort_unless($case->save(), 409);
        if ($data['equipment']) {
            app(EquipmentLinks::class)->attachCase($actor, $case, $data['equipment'], app(EquipmentServiceHistory::class));
        }
    }

    public static function candidates(int $lab): Builder
    {
        return VAPNonConformity::where('lab_id', $lab)->whereNull('qualification_supplier_id')
            ->whereIn('status', ['opened', 'in_progress'])->whereNull('verified_at')
            ->where(fn ($q) => $q->whereNull('occurrence_area')->orWhere('occurrence_area', '!=', 'procurement_receipt'));
    }

    private function manager(int $user, int $lab): User
    {
        $actor = app(LaboratoryWorkflowMutationAccess::class)->operator($user, $lab, 'edit_isuppliers');
        abort_unless(! session()->has('impersonate') && $actor->can('view_isuppliers') && $actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);

        return $actor;
    }

    /** @param array<string,mixed> $values */
    public function link(int $user, int $lab, int $id, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $id, $values): void {
            $actor = $this->manager($user, $lab);
            $supplier = InventoryItemSupplier::lockForUpdate()->findOrFail($id);
            $assessment = InventorySupplierAssessment::current($lab)->where('inventory_item_supplier_id', $id)->first();
            $case = self::candidates($lab)
                ->lockForUpdate()->find($values['non_conformity_id']);
            if (! $case || $case->workflow_revision !== (int) $values['case_revision']
                || ! hash_equals(self::revision($lab, $supplier, $assessment), $values['revision'])) {
                throw ValidationException::withMessages(['non_conformity_id' => 'A avaliação ou o dossier mudaram. Confirme a ligação antes de continuar.']);
            }
            $case->qualification_supplier_id = $id;
            $case->supplier_assessment_id = $assessment?->id;
            $case->supplier_link = ['kind' => 'linked', 'by' => $actor->name, 'user_id' => $user, 'at' => now()->toIso8601String(),
                'reason' => $values['reason'], 'label' => $assessment?->reference()];
            $case->workflow_revision++;
            $case->workflow_history = [...($case->workflow_history ?? []), [
                'action' => 'edited', 'revision' => $case->workflow_revision, 'actor_id' => $user, 'actor_name' => $actor->name,
                'at' => now()->toIso8601String(), 'from' => $case->status, 'to' => $case->status,
                'evidence' => 'Associou o fornecedor '.$supplier->name.'. '.$values['reason'],
            ]];
            abort_unless($case->save(), 409);
            $this->manager($user, $lab);
            app(SupplierAssessmentNotifier::class)->notifyDeviation($case, $actor);
        });
    }

    /** @return array<string,mixed>|null */
    public function forCase(User $reader, VAPNonConformity $case): ?array
    {
        if (! $case->qualification_supplier_id) {
            return null;
        }
        $supplier = $reader->can('view_isuppliers')
            ? InventoryItemSupplier::withTrashed()->find($case->qualification_supplier_id) : null;
        if (! $supplier) {
            return ['linked' => true];
        }
        $assessment = $case->supplier_assessment_id
            ? InventorySupplierAssessment::where('lab_id', $case->lab_id)->where('inventory_item_supplier_id', $supplier->id)
                ->find($case->supplier_assessment_id) : null;
        $origin = null;
        if ($case->supplier_order_id && $reader->can('view_iorders')) {
            $order = InventoryOrder::forLaboratory($case->lab_id)->where('supplier_id', $supplier->id)->find($case->supplier_order_id);
            if ($order) {
                $origin = ['name' => $order->reference ?: 'Pedido '.$order->seq.'/'.$order->order_year,
                    'url' => route('vap-inventory.orders.show', $order->id)];
            }
        }
        if ($case->supplier_task_id && $reader->can('view_maintenance_tasks') && $reader->can('view_iequipments')) {
            $task = MaintenanceTask::forLaboratory($case->lab_id)->where('supplier_id', $supplier->id)->find($case->supplier_task_id);
            if ($task) {
                $origin = ['name' => $task->maintenance_task_no.' · '.$task->name,
                    'url' => route('vap-maintenance.tasks.show', $task)];
            }
        }

        return [
            'linked' => true, 'name' => $supplier->name, 'url' => self::url($supplier->id, $assessment?->id),
            'reference' => $assessment?->reference(), 'reason' => $case->supplier_link['reason'] ?? null,
            'origin' => $origin, 'critical' => $case->severity === 'critical' && ! $case->verified_at && $case->status !== 'closed',
        ];
    }
}
