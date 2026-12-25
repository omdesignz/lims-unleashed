<?php

namespace App\Actions;

use App\Models\CalibrationCertificate;
use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\MaintenanceTask;
use App\Models\User;
use App\Services\CalibrationTraceUsage;
use App\Services\EquipmentImpact;
use App\Services\EquipmentLinks;
use App\Services\EquipmentServiceHistory;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SupplierQualification;
use App\Support\EquipmentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordEquipmentWork
{
    public const OPERATIONS = [
        'configure', 'hold', 'plan', 'start', 'stop', 'complete', 'assess', 'verify', 'release', 'return', 'retire', 'reactivate', 'request', 'link', 'withdraw',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly EquipmentServiceHistory $history,
        private readonly EquipmentImpact $impact,
        private readonly EquipmentLinks $links,
        private readonly SaveMaintenanceTask $saveTask,
    ) {}

    /** @param array<string,mixed> $values */
    public function execute(int $user, int $lab, int $id, string $revision, array $values): string
    {
        return DB::transaction(function () use ($user, $lab, $id, $revision, $values): string {
            abort_if(session()->has('impersonate'), 403);
            $op = $values['operation'];
            $actor = $this->access->operator($user, $lab, 'view_iequipments');
            abort_unless(match ($op) {
                'plan' => $actor->can('add_maintenance_tasks'),
                'assess' => ! empty($values['task_id'])
                    ? $actor->can('edit_maintenance_tasks') && $actor->can('view_maintenance_tasks')
                    : EquipmentStatus::manages($actor) && $actor->can('view_calibrations'),
                'start','complete','stop' => $actor->can('edit_maintenance_tasks') && $actor->can('view_maintenance_tasks'),
                'hold','verify' => EquipmentStatus::verifies($actor),
                'link','request','withdraw' => true,
                default => EquipmentStatus::manages($actor),
            }, 403);
            $item = InventoryItem::forLaboratory($lab)->equipment()->lockForUpdate()->findOrFail($id);
            $control = $this->history->locked($item, $revision);
            if ($control->state === 'retired' && ! in_array($op, ['reactivate', 'link', 'withdraw'], true)) {
                $this->invalid('Reabra o equipamento retirado antes de continuar.');
            }
            if (in_array($op, ['verify', 'release'], true)) {
                CalibrationTraceUsage::ensureEquipmentClear($control);
            }
            if ($control->active_calibration_job_id && ! in_array($op, ['link', 'request', 'withdraw', 'plan'], true)) {
                $this->invalid('Conclua ou cancele a ordem de calibração interna antes de continuar.');
            }
            if ($control->active_task_id && ! in_array($op, ['complete', 'stop', 'link', 'request', 'withdraw', 'plan'], true)) {
                $this->invalid('Conclua ou interrompa a manutenção em curso.');
            }
            if ($op === 'assess') {
                $this->assess($item, $control, $actor, $values);

                return 'Decisão metrológica registada. Consulte o estado antes de utilizar o equipamento.';
            }
            if ($op === 'complete') {
                $this->complete($item, $control, $actor, $values);

                return 'Intervenção registada. Consulte o estado antes de utilizar o equipamento.';
            }

            $details = match ($op) {
                'configure' => $this->configure($control, $values),
                'plan' => $this->plan($item, $actor, $values),
                'start' => $this->start($item, $control, $values),
                'hold','request','link','withdraw' => $this->intervene($item, $control, $actor, $values),
                'verify' => $this->verify($item, $control, $actor, $values),
                'release','retire' => $this->decide($item, $control, $actor, $values),
                'return','reactivate','stop' => $this->reopen($control, $values),
            };
            $this->history->record($control, $actor, $op, $details, $values['attachment_files'] ?? []);

            return match ($op) {
                'verify' => $details['passed'] ? 'Verificação conforme. Falta autorizar o uso.' : 'Verificação não conforme. O equipamento está fora de serviço.',
                'withdraw' => 'Pedido retirado. O estado do equipamento mantém-se.',
                default => EquipmentControl::EVENTS[$op].'.',
            };
        }, 3);
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function configure(EquipmentControl $control, array $values): array
    {
        $owner = $this->ownership->eligibleUsers($control->lab_id)->whereKey($values['owner_id'])->lockForUpdate()->first();
        if (! $owner) {
            $this->invalid('Seleccione uma pessoa activa deste laboratório.', 'owner_id');
        }
        $plan = Arr::only($values, ['owner_id', 'critical', 'calibration_required', 'procedure', 'interval_days']);
        $control->fill($plan);
        if (! $control->calibration_required && $control->calibration_disposition) {
            $this->invalid('Já existe um registo de calibração. Conserve o controlo metrológico.', 'calibration_required');
        }
        if ($values['first_due_on'] ?? null) {
            if ($control->verified_on || ($control->verification_due_on && $control->verification_due_on->lt($values['first_due_on']))) {
                $this->invalid('Registe uma verificação para prolongar o prazo.', 'first_due_on');
            }
            $control->verification_due_on = $values['first_due_on'];
        }
        if ($control->verified_on) {
            $due = $control->verified_on->copy()->addDays($control->interval_days);
            if (! $control->verification_due_on || $due->lt($control->verification_due_on)) {
                $control->verification_due_on = $due;
            }
        }
        if ($control->isDirty(['critical', 'calibration_required', 'procedure']) && in_array($control->state, ['available', 'review'], true)) {
            $control->state = 'verification';
            $control->check_after = today();
        }

        return [...$plan, 'owner' => $owner->name, 'verification_due_on' => $control->verification_due_on?->toDateString()];
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function intervene(InventoryItem $item, EquipmentControl $control, User $actor, array $values): array
    {
        $details = [];
        if ($values['operation'] !== 'hold') {
            $details['link_id'] = $this->links->associate($control, $actor, $values);
            if (in_array($values['operation'], ['link', 'withdraw'], true)) {
                return $details;
            }
        } else {
            $details['reason'] = $values['reason'];
        }
        if (! $control->active_task_id && ! $control->active_calibration_job_id) {
            $control->state = 'held';
        }
        $control->check_after = today();
        $details['impact'] = $this->impact->flag($item, $control, $actor, $values['affected_from'] ?? null);

        return $details;
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function verify(InventoryItem $item, EquipmentControl $control, User $actor, array $values): array
    {
        $date = CarbonImmutable::parse($values['verified_on']);
        if ($control->check_after?->gt($date) || $control->verified_on?->gt($date) || $item->last_calibration_date?->gt($date)) {
            $this->invalid('A verificação deve ser posterior ou igual à última intervenção.', 'verified_on');
        }
        $checks = array_map($this->evaluate(...), $values['checks']);
        $pass = ! in_array(false, array_column($checks, 'passed'), true);
        $details = [...Arr::only($values, ['verified_on', 'reference', 'notes']), 'checks' => $checks, 'passed' => $pass];
        $control->check_after = $date;
        if (! $pass) {
            if (($values['affected_from'] ?? '') > $values['verified_on']) {
                $this->invalid('O início do período não pode ser posterior à verificação.', 'affected_from');
            }
            $control->state = 'held';
            $details['impact'] = $this->impact->flag($item, $control, $actor, $values['affected_from'] ?? null);

            return $details;
        }

        if ($issue = EquipmentStatus::calibrationIssue($item, $control)) {
            $this->invalid($issue);
        }
        $limit = $control->interval_days ? $date->addDays($control->interval_days) : null;
        $due = ($values['verification_due_on'] ?? null) ? CarbonImmutable::parse($values['verification_due_on']) : $limit;
        if (! $due || $due->lt(today()) || ($limit && $due->gt($limit))) {
            $this->invalid('Indique uma data válida dentro do intervalo do plano.', 'verification_due_on');
        }
        $control->state = 'review';
        $control->verified_on = $date;
        $control->verified_by_id = $actor->id;
        $control->verification_due_on = $due;

        return [...$details, 'verification_due_on' => $due->toDateString()];
    }

    /** @param array<string,mixed> $check @return array<string,mixed> */
    private function evaluate(array $check): array
    {
        if ($check['kind'] === 'observation') {
            return [...Arr::only($check, ['kind', 'label', 'observation']), 'passed' => $check['outcome'] === 'pass'];
        }
        $difference = $this->millionths($check['measured']) - $this->millionths($check['target']);

        return [
            ...Arr::only($check, ['kind', 'label', 'target', 'measured', 'tolerance', 'unit']),
            'difference' => $difference / 1000000, 'passed' => abs($difference) <= $this->millionths($check['tolerance']),
        ];
    }

    /** Keep tolerance boundaries exact for inputs validated to six decimal places. */
    private function millionths(string $decimal): int
    {
        [$integer,$fraction] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, '');
        $value = (int) ($integer.str_pad($fraction, 6, '0'));

        return str_starts_with($decimal, '-') ? -$value : $value;
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function decide(InventoryItem $item, EquipmentControl $control, User $actor, array $values): array
    {
        $release = $values['operation'] === 'release';
        if (! $release && $control->calibration_disposition === 'pending') {
            $this->invalid('Decida a calibração pendente antes de retirar o equipamento de serviço.');
        }
        if (! $release && $item->maintenance_tasks()->where('is_executed', false)->exists()) {
            $this->invalid('Conclua ou arquive as intervenções planeadas antes de retirar o equipamento de serviço.');
        }
        if ($release) {
            if ($control->state !== 'review' || ! $control->verified_on || ! $control->verified_by_id || ! $control->verification_due_on || $control->verification_due_on->lt(today())) {
                $this->invalid('É necessária uma verificação conforme e válida antes de autorizar o uso.');
            }
            if ($control->critical && $control->verified_by_id === $actor->id) {
                $this->invalid('O equipamento é crítico. A autorização deve ser dada por outra pessoa.');
            }
            if ($issue = EquipmentStatus::calibrationIssue($item, $control)) {
                $this->invalid($issue);
            }
        }
        if ($control->impact_required && blank($values['impact_assessment'] ?? null)) {
            $this->invalid('Registe o impacto nos resultados anteriores e as medidas tomadas.', 'impact_assessment');
        }
        $details = Arr::only($values, ['reason', 'impact_assessment']);
        if ($control->impact_required) {
            $details['reviewed_ids'] = EquipmentImpact::outstandingIds($control)->all();
        }
        $this->links->resolve($control, $actor, $values['operation'], $values['reason']);
        $control->impact_required = false;
        $control->state = $release ? 'available' : 'retired';

        return $details;
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function reopen(EquipmentControl $control, array $values): array
    {
        $expected = ['return' => 'review', 'reactivate' => 'retired', 'stop' => 'maintenance'][$values['operation']];
        if ($control->state !== $expected) {
            $this->invalid('Esta operação não corresponde ao estado actual.');
        }
        $task = $control->active_task_id;
        $control->active_task_id = null;
        $control->check_after = today();
        $control->state = $task ? 'held' : 'verification';

        return ['reason' => $values['reason'], 'task_id' => $task];
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function plan(InventoryItem $item, User $actor, array $values): array
    {
        $previous = null;
        if ($values['task_id'] ?? null) {
            abort_unless($actor->can('view_maintenance_tasks'), 403);
            $previous = $this->task($item, $values);
            if (! $previous->is_executed || ! $previous->periodicity || (int) $previous->category_id !== (int) $values['category_id']
                || $previous->periodicity_unit === 'hours'
                || (in_array($previous->category?->code, ['CAL_INT', 'CAL_EXT'], true) && $previous->calibration_status !== 'approved')
                || $previous->previous_date?->gte($values['due_date'])
                || MaintenanceTask::query()->where('previous_task_id', $previous->id)->exists()) {
                $this->invalid('Confirme a categoria e a data. Só é possível planear uma continuação por intervenção.', 'task_id');
            }
        }
        $task = $this->saveTask->execute($actor->id, $item->lab_id, [
            ...Arr::only($values, ['name', 'category_id', 'description', 'acceptance_criteria', 'periodicity', 'periodicity_unit', 'supplier_id', 'due_date']),
            'equipment_id' => $item->id, 'is_planned' => true, 'executed_by_supplier' => filled($values['supplier_id'] ?? null),
        ], evidence: ['previous_task_id' => $previous?->id]);

        return ['name' => $task->name, 'number' => $task->maintenance_task_no, 'task_id' => $task->id, 'due_date' => $task->due_date->toDateString(), 'previous_task_id' => $previous?->id];
    }

    /** @param array<string,mixed> $values */
    private function task(InventoryItem $item, array $values): MaintenanceTask
    {
        $task = MaintenanceTask::forLaboratory($item->lab_id)->where('equipment_id', $item->id)
            ->with('category')->lockForUpdate()->findOrFail($values['task_id']);
        if (! hash_equals($task->revision(), $values['task_revision'])) {
            $this->invalid('Esta tarefa mudou. Reabra a ficha para confirmar os dados.', 'task_id');
        }

        return $task;
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function start(InventoryItem $item, EquipmentControl $control, array $values): array
    {
        $task = $this->task($item, $values);
        if ($task->is_executed) {
            $this->invalid('Esta tarefa já foi concluída.', 'task_id');
        }
        if ($task->executed_by_supplier) {
            app(SupplierQualification::class)->service($item->lab_id, $task, $task->category?->code);
            abort_unless($task->save(), 409);
        }
        $control->state = 'maintenance';
        $control->check_after = today();
        $control->active_task_id = $task->id;

        return ['name' => $task->name, 'number' => $task->maintenance_task_no, 'task_id' => $task->id];
    }

    /** @param array<string,mixed> $values */
    private function complete(InventoryItem $item, EquipmentControl $control, User $actor, array $values): void
    {
        $task = $this->task($item, $values);
        if ($task->is_executed || ($control->active_task_id && $task->id !== $control->active_task_id)) {
            $this->invalid('Esta intervenção já foi concluída ou há outra em curso.', 'task_id');
        }
        $data = ['result' => $values['result'], 'performed_on' => $values['performed_on'], 'is_executed' => true];
        if (in_array($task->category?->code, ['CAL_INT', 'CAL_EXT'], true)) {
            if (blank($values['calibration_status'] ?? null)) {
                $this->invalid('Indique a decisão metrológica.', 'calibration_status');
            }
            $data += Arr::only($values, ['calibration_status', 'calibration_certificate_no']);
            if ($data['calibration_status'] === 'approved' && ! $task->periodicity && empty($values['valid_until'])) {
                $this->invalid('Indique até quando a calibração é válida.', 'valid_until');
            }
            if ($data['calibration_status'] === 'approved' && ! $task->periodicity) {
                $data['periodicity'] = (int) CarbonImmutable::parse($values['performed_on'])->diffInDays($values['valid_until']);
                $data['periodicity_unit'] = 'days';
            }
        }
        $this->saveTask->execute($actor->id, $item->lab_id, $data, $task->id, $values);
    }

    /** @param array<string,mixed> $values */
    private function assess(InventoryItem $item, EquipmentControl $control, User $actor, array $values): void
    {
        $certificate = null;
        if ($control->certificate_id) {
            $certificate = CalibrationCertificate::query()->where('lab_id', $item->lab_id)->lockForUpdate()->findOrFail($control->certificate_id);
            if ($certificate->status !== 'issued' || ! $certificate->isIntact()) {
                $this->invalid('O certificado deixou de ser válido. Reveja a ordem de calibração.');
            }
        }
        if (empty($values['task_id'])) {
            $calibration = $control->latestCalibration();
            if (! $certificate || $control->calibration_disposition !== 'pending' || ! $calibration || $control->pendingCalibrationTask()) {
                $this->invalid('Confirme a intervenção que aguarda decisão.', 'task_id');
            }
            $this->history->calibrated($item, $control, $actor, [
                'performed_on' => $calibration['performed_on'], 'certificate' => $certificate->number, 'reason' => $values['reason'],
            ], $values['calibration_status'], $values['valid_until'] ?? null, [...$values, 'certificate_id' => $certificate->id]);

            return;
        }
        $task = $this->task($item, $values);
        if (! $task->is_executed || ! $task->previous_date || $control->pendingCalibrationTask() !== $task->id
            || ! in_array($task->calibration_status, [null, 'pending'], true)) {
            $this->invalid('Esta calibração já não aguarda decisão.', 'task_id');
        }
        $date = $task->previous_date->toDateString();
        $approved = $values['calibration_status'] === 'approved';
        $until = $approved ? $values['valid_until'] : null;
        if ($approved && $until <= $date) {
            $this->invalid('A validade deve terminar depois da execução.', 'valid_until');
        }
        $task->calibration_status = $values['calibration_status'];
        $task->calibration_certificate_no = $certificate?->number ?? $values['calibration_certificate_no'] ?? $task->calibration_certificate_no;
        $task->due_date = $until ?? $date;
        $task->next_date = $until && $task->periodicity && $task->periodicity_unit
            ? CarbonImmutable::parse($until)->addUnit($task->periodicity_unit, (int) $task->periodicity, false) : null;
        abort_unless($task->save(), 409, 'Não foi possível registar a decisão.');
        $this->history->calibrated($item, $control, $actor, [
            'task_id' => $task->id, 'number' => $task->maintenance_task_no, 'name' => $task->name, 'performed_on' => $date,
            'certificate' => $task->calibration_certificate_no, 'reason' => $values['reason'],
        ], $task->calibration_status, $until, [...$values, 'certificate_id' => $control->certificate_id]);
    }

    private function invalid(string $message, string $field = 'operation'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
