<?php

namespace App\Services;

use App\Models\InventoryItemSupplier;
use App\Models\InventorySupplierAssessment;
use App\Models\MaintenanceTask;
use App\Models\User;
use App\Models\VAPNonConformity;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The operational decision is local to the laboratory, even when the supplier directory is shared. */
final class SupplierQualification
{
    /** @param Collection<int, InventoryItemSupplier> $suppliers */
    public function decorate(Collection $suppliers, int $lab, User $reader): Collection
    {
        $cards = $this->cards($lab, $suppliers->pluck('id')->all());

        return $suppliers->each(function (InventoryItemSupplier $supplier) use ($cards, $reader): void {
            $card = $cards[$supplier->id];
            $supplier->setAttribute('latest_assessment', $card['current']);
            $supplier->setAttribute('qualification', [
                ...$card,
                'create_case' => ! session()->has('impersonate') && $reader->can('view_occurrences') && $reader->can('add_occurrences'),
                'equipment' => $reader->can('view_iequipments'),
                'url' => $reader->can('view_isuppliers') ? route('supplier-assessments.show', $supplier->id) : null,
            ]);
        });
    }

    /** @return Collection<int,InventoryItemSupplier> */
    public function options(int $lab, User $reader): Collection
    {
        return $this->decorate(InventoryItemSupplier::orderBy('name')->get(['id', 'name', 'address', 'currency']), $lab, $reader);
    }

    /** @param list<int> $ids
     * @return Collection<int,array<string,mixed>> */
    public function cards(int $lab, array $ids): Collection
    {
        if (! $ids) {
            return collect();
        }
        $ids = array_values(array_unique($ids));
        $directory = InventoryItemSupplier::withTrashed()->whereKey($ids)->get(['id', 'name', 'qualification_required', 'deleted_at'])->keyBy('id');
        $current = InventorySupplierAssessment::current($lab)->whereIn('inventory_item_supplier_id', $ids)
            ->get()->keyBy('inventory_item_supplier_id');
        $pending = InventorySupplierAssessment::where('lab_id', $lab)->whereIn('inventory_item_supplier_id', $ids)
            ->whereIn('phase', ['pending', 'returned'])->pluck('phase', 'inventory_item_supplier_id');
        $cases = VAPNonConformity::where('lab_id', $lab)->whereIn('qualification_supplier_id', $ids)
            ->awaitingVerification()->whereIn('severity', ['critical', 'high'])
            ->get(['qualification_supplier_id', 'severity'])->groupBy('qualification_supplier_id');

        return collect($ids)->mapWithKeys(fn (int $id): array => [$id => $this->describe(
            $directory->get($id), $current->get($id), $pending->get($id), $cases->get($id, collect())
        )]);
    }

    /** @return array<string,mixed> */
    private function describe(?InventoryItemSupplier $supplier, ?InventorySupplierAssessment $active, ?string $pending, Collection $cases): array
    {
        $renew = $active?->next_review_at?->isBefore(today()) ?? false;
        $overdue = in_array($active?->action_state, ['open', 'verification'], true) && $active->follow_up_due_at?->isBefore(today());
        $denied = match (true) {
            ! $supplier || $supplier->trashed() => 'Fornecedor arquivado.',
            (bool) $active?->held_at => 'Qualificação suspensa até nova decisão.',
            in_array($active?->status, ['suspended', 'rejected'], true) => 'Fornecedor suspenso ou rejeitado na avaliação em vigor.',
            $cases->contains('severity', 'critical') => 'Uma não conformidade crítica aguarda verificação da eficácia.',
            $active && isset($active->evidence_snapshot['name']) && $active->evidence_snapshot['name'] !== $supplier->name,
            $supplier->qualification_required && $active?->phase === 'legacy' => 'A identificação mudou. Reavalie o fornecedor.',
            ! $active && ($pending !== null || $supplier->qualification_required) => 'A primeira qualificação ainda não foi aprovada.',
            $active?->risk_level === 'critical' && ! $active->approved_supplier => 'Risco crítico sem aprovação.',
            $overdue && $active->status === 'conditional' => 'O prazo das condições terminou sem verificação da eficácia.',
            $renew && $active->phase === 'decided' => 'Prazo de qualificação ultrapassado. Conclua a reavaliação.',
            default => null,
        };
        $warning = match (true) {
            ! $active => 'O fornecedor não tem avaliação formal. Registe uma avaliação.',
            $renew => 'A avaliação do fornecedor está vencida e deve ser revista.',
            $cases->isNotEmpty() => 'Uma não conformidade grave aguarda verificação da eficácia.',
            $active->status === 'conditional' => 'Verifique as condições antes de contratar.',
            in_array($active->risk_level, ['high', 'critical'], true), ! $active->approved_supplier => 'O fornecedor requer acompanhamento reforçado.',
            default => null,
        };
        $scopes = $active?->supply_scopes ?? array_keys(InventorySupplierAssessment::SCOPES);
        $blocked = [];
        foreach (InventorySupplierAssessment::SCOPES as $key => $label) {
            $blocked[$key] = $denied ?? (in_array($key, $scopes, true) ? null : $label.' fora do âmbito aprovado.');
        }

        return [
            'current' => $active ? [
                ...$active->only(['id', 'status', 'risk_level', 'total_score', 'approved_supplier']),
                'next_review_at' => $active->next_review_at?->toDateString(),
                'reference' => $active->reference(), 'assessment_date' => $active->assessment_date->toDateString(),
            ] : null,
            'scopes' => $scopes, 'conditions' => $active?->scope_notes, 'pending' => $pending,
            'blocked' => $blocked, 'reason' => $denied, 'warning' => $denied ? null : $warning,
            'action_due' => $active?->action_state && $active->action_state !== 'verified' ? $active->follow_up_due_at?->toDateString() : null,
        ];
    }

    /** Call after locking the laboratory and supplier, including for imports and batch operations.
     * @param array<string,mixed>|null $card
     * @return array<string,mixed> */
    public function commitment(int $lab, InventoryItemSupplier $supplier, string $scope, ?array $card = null): array
    {
        $card ??= $this->cards($lab, [$supplier->id])[$supplier->id];
        if ($supplier->trashed() || ! isset(InventorySupplierAssessment::SCOPES[$scope]) || $card['blocked'][$scope]) {
            throw ValidationException::withMessages(['supplier_id' => 'Fornecedor bloqueado. '.($card['blocked'][$scope] ?? 'Escolha um fornecedor activo.')]);
        }

        return [
            'supplier_id' => $supplier->id, 'name' => $supplier->name, 'scope' => $scope,
            'checked_at' => now()->toIso8601String(), 'assessment' => $card['current'],
            'conditions' => $card['conditions'], 'warning' => $card['warning'],
        ];
    }

    /** Capture the decision when work is commissioned or starts. The task and lab must be locked. */
    public function service(int $lab, MaintenanceTask $task, ?string $category): void
    {
        if (! $task->executed_by_supplier) {
            $task->supplier_decision = null;

            return;
        }
        $supplier = InventoryItemSupplier::lockForUpdate()->find($task->supplier_id);
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'Escolha um fornecedor activo para executar a intervenção.']);
        }
        $decision = $this->commitment($lab, $supplier, self::serviceScope($category));
        $task->supplier_decision = $decision + ['scheduled_on' => $task->is_planned ? $task->due_date?->toDateString() : null];
    }

    public static function serviceScope(?string $category): string
    {
        return in_array($category, ['CAL_INT', 'CAL_EXT'], true) ? 'calibration' : 'maintenance';
    }
}
