<?php

namespace App\Support;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

final class EquipmentStatus
{
    /** Attributes whose alteration calls the previous verification into question. */
    public const TECHNICAL = [
        'model' => 'Modelo', 'serial_number' => 'Número de série', 'range' => 'Gama de medição',
        'resolution' => 'Resolução', 'precision' => 'Precisão', 'firmware' => 'Firmware', 'software' => 'Software',
        'acceptance_criteria' => 'Critérios de aceitação', 'metrological_uncertainty_value' => 'Incerteza metrológica',
        'metrological_uncertainty_unit' => 'Unidade da incerteza', 'metrological_traceability_reference' => 'Rastreabilidade',
        'eq_cat_id' => 'Categoria de equipamento', 'last_calibration_date' => 'Última calibração',
        'next_calibration_date' => 'Próxima calibração', 'metrology_review_due_at' => 'Próxima revisão metrológica',
    ];

    public const SUMMARY = 'equipmentControl:id,inventory_item_id,lab_id,state,verified_on,verification_due_on,calibration_disposition,calibration_required,critical,owner_id,active_task_id,impact_required,active_calibration_job_id';

    public static function manages(User $user): bool
    {
        return ! session()->has('impersonate') && $user->can('view_iequipments') && $user->can('edit_iequipments');
    }

    public static function verifies(User $user): bool
    {
        return self::manages($user) || (! session()->has('impersonate') && $user->can('view_iequipments') && $user->can('edit_maintenance_tasks'));
    }

    public static function revision(InventoryItem $item, ?EquipmentControl $control): string
    {
        return hash('sha256', json_encode([
            Arr::only($item->getRawOriginal(), ['id', 'lab_id', 'name', 'internal_code', 'code', 'updated_at', ...array_keys(self::TECHNICAL)]),
            $control?->revision(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed>|null */
    public static function forCalibration(?InventoryItem $item, User $actor, int $labId): ?array
    {
        if (! $item || (int) $item->lab_id !== $labId || ! $actor->can('view_iequipments')) {
            return null;
        }

        return [...$item->only('id', 'name', 'internal_code', 'code'), 'status' => self::summary($item)];
    }

    /** The calibration schedule must not count an old date as a valid future calibration. */
    public static function awaitingCalibration(Builder $control): Builder
    {
        return $control->where(fn (Builder $q) => $q->whereNotNull('active_calibration_job_id')->orWhereIn('calibration_disposition', ['rejected', 'voided', 'pending'])
            ->orWhere(fn (Builder $required) => $required->where('calibration_required', true)
                ->where(fn (Builder $missing) => $missing->whereNull('i_items.next_calibration_date')->orWhereNull('i_items.last_calibration_date'))));
    }

    public static function pendingCalibration(InventoryItem $item): bool
    {
        $control = $item->equipmentControl;

        return $control?->active_calibration_job_id !== null || in_array($control?->calibration_disposition, ['rejected', 'voided', 'pending'], true)
            || ($control?->calibration_required && (! $item->last_calibration_date || ! $item->next_calibration_date));
    }

    public static function calibrationIssue(InventoryItem $item, ?EquipmentControl $control): ?string
    {
        return match (true) {
            $control?->active_calibration_job_id !== null => 'Ordem de calibração interna em curso.',
            $control?->calibration_disposition === 'rejected' => 'Calibração reprovada. Registe uma nova calibração aprovada.',
            $control?->calibration_disposition === 'voided' => 'Certificado anulado. Registe uma nova calibração aprovada.',
            $control?->calibration_disposition === 'pending' => 'Calibração pendente. É necessária uma decisão metrológica.',
            $control?->calibration_required && (! $item->last_calibration_date || ! $item->next_calibration_date) => 'Registe a calibração e a data de validade.',
            $item->last_calibration_date?->gt(today()) => 'A data de calibração ainda não chegou.',
            $item->next_calibration_date?->lt(today()) => 'Calibração vencida. Registe a nova calibração.',
            $item->metrology_review_due_at?->lt(today()) => 'Revisão metrológica em atraso. Actualize os dados técnicos.',
            $item->metrology_status === 'hold' => 'A validade da calibração deve ser posterior à data da execução.',
            $item->metrology_status === 'incomplete' => 'Complete a incerteza, a unidade e a referência de rastreabilidade.',
            default => null,
        };
    }

    /** @return array{state:string,key:string,label:string,ready:bool,critical:bool,due_on:?string,late:bool,soon:bool,calibration_issue:?string} */
    public static function summary(InventoryItem $item): array
    {
        $control = $item->equipmentControl;
        $state = $control?->state ?? 'available';
        $due = $control?->verification_due_on;
        $late = $due?->lt(today()) ?? false;
        $issue = self::calibrationIssue($item, $control);
        $key = match (true) {
            $control && (int) $control->lab_id !== (int) $item->lab_id => 'unavailable',
            $state === 'retired' => 'retired',
            $control?->active_calibration_job_id !== null => 'calibrating',
            $control?->active_task_id !== null => 'maintenance',
            $state === 'held' => 'held',
            $issue !== null => 'calibration',
            $late => 'overdue',
            default => $state,
        };

        return [
            'state' => $state, 'key' => $key, 'label' => EquipmentControl::STATES[$key] ?? match ($key) {
                'calibration' => 'Controlo metrológico pendente', 'overdue' => 'Verificação vencida', default => 'Indisponível',
            },
            'ready' => $key === 'available', 'critical' => $control?->critical ?? false, 'due_on' => $due?->toDateString(),
            'late' => $late, 'soon' => ! $late && $due?->lte(today()->addDays(30)), 'calibration_issue' => $issue,
        ];
    }
}
