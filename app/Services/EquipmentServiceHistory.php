<?php

namespace App\Services;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationJob;
use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\MaintenanceTask;
use App\Models\User;
use App\Support\EquipmentStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** All writers lock the inventory item first. A missing control means a legacy instrument. */
final class EquipmentServiceHistory
{
    public function __construct(
        private readonly EquipmentImpact $impact,
        private readonly NonConformityEvidence $files,
    ) {}

    public function locked(InventoryItem $item, ?string $revision = null, string $initial = 'available'): EquipmentControl
    {
        $control = $item->equipmentControl()->lockForUpdate()->first();
        abort_if($control && $control->lab_id !== (int) $item->lab_id, 404);
        if ($revision !== null && ! hash_equals(EquipmentStatus::revision($item, $control), $revision)) {
            throw ValidationException::withMessages(['revision' => 'A ficha do equipamento mudou. Reabra-a antes de continuar.']);
        }
        $control ??= $item->equipmentControl()->create(['lab_id' => $item->lab_id, 'state' => $initial])->refresh();
        $item->setRelation('equipmentControl', $control);

        return $control;
    }

    /** @param array<string,mixed> $details
     * @param list<UploadedFile> $attachments */
    public function record(EquipmentControl $control, User $actor, string $operation, array $details = [], array $attachments = []): void
    {
        abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
        $before = $control->getRawOriginal();
        $control->events = [...($control->events ?? []), [
            'operation' => $operation, 'actor_id' => $actor->id, 'by' => $actor->name,
            'at' => now()->toIso8601String(), 'state' => $control->state, 'details' => $details,
            'files' => $attachments ? $this->files->add($control, $attachments) : [],
        ]];
        abort_unless($control->save(), 409, 'Não foi possível guardar a intervenção.');
        ISOActivityLog::recordQualityChange($control->refresh(), $actor, $operation, EquipmentControl::EVENTS[$operation], $before);
    }

    public function register(InventoryItem $item, User $actor): void
    {
        $control = $this->locked($item, initial: 'commissioning');
        $control->check_after = today();
        $this->record($control, $actor, 'register', $item->only('name', 'code', 'internal_code', 'model', 'serial_number'));
    }

    /** @param list<array{field:string,label:string,before:?string,after:?string}> $changes */
    public function changed(InventoryItem $item, User $actor, array $changes): void
    {
        $control = $this->locked($item);
        if (in_array($control->state, ['available', 'review'], true)) {
            $control->state = 'verification';
        }
        $control->check_after = today();
        $this->record($control, $actor, 'change', ['fields' => array_column($changes, 'field'), 'changes' => $changes]);
    }

    public function receive(CalibrationJob $job, int $itemId, User $actor): void
    {
        $item = InventoryItem::forLaboratory($job->lab_id)->equipment()->lockForUpdate()->find($itemId);
        if (! $item || $job->customer_id) {
            throw ValidationException::withMessages(['items' => 'Confirme o equipamento do laboratório antes de abrir a ordem.']);
        }
        $control = $this->locked($item);
        if ($control->state === 'retired' || $control->active_task_id || $control->active_calibration_job_id) {
            throw ValidationException::withMessages(['items' => $item->name.' está retirado ou já tem uma intervenção em curso. Consulte a ficha do equipamento.']);
        }

        $control->active_calibration_job_id = $job->id;
        $control->state = 'calibrating';
        $control->check_after = today();
        $this->record($control, $actor, 'receive', ['job_id' => $job->id, 'number' => $job->number, 'received_on' => $job->received_at->toDateString()]);
    }

    public function cancel(CalibrationJob $job, User $actor, string $reason): void
    {
        $id = EquipmentControl::query()->where('lab_id', $job->lab_id)->where('active_calibration_job_id', $job->id)->value('inventory_item_id');
        if (! $id) {
            return;
        }
        $item = InventoryItem::forLaboratory($job->lab_id)->equipment()->lockForUpdate()->findOrFail($id);
        $control = $this->locked($item);
        abort_unless($control->active_calibration_job_id === $job->id, 409);
        $control->active_calibration_job_id = null;
        $control->state = $control->impact_required ? 'held' : 'verification';
        $control->check_after = today();
        $this->record($control, $actor, 'cancel', ['job_id' => $job->id, 'number' => $job->number, 'reason' => $reason]);
    }

    /** @param array<string,mixed> $evidence */
    public function completed(InventoryItem $item, MaintenanceTask $task, User $actor, array $evidence): void
    {
        $control = $this->locked($item, $evidence['revision'] ?? null);
        if ($control->active_calibration_job_id && $control->active_calibration_job_id !== ($evidence['job_id'] ?? null)) {
            throw ValidationException::withMessages(['task_ids' => 'Há uma ordem de calibração interna em curso. Conclua ou cancele a ordem.']);
        }
        if ($control->state === 'retired' || ($control->active_task_id && $control->active_task_id !== (int) $task->id)) {
            throw ValidationException::withMessages(['task_ids' => 'Reabra o equipamento ou termine primeiro a intervenção em curso.']);
        }
        if ($control->active_task_id && $task->previous_date->lt($control->check_after)) {
            throw ValidationException::withMessages(['performed_on' => 'A execução não pode ser anterior ao início da intervenção.']);
        }
        $control->active_task_id = null;
        $details = [
            'task_id' => $task->id, 'number' => $task->maintenance_task_no, 'name' => $task->name,
            'performed_on' => $task->previous_date->toDateString(), 'result' => $task->result,
            'certificate' => $task->calibration_certificate_no, 'criteria' => $task->acceptance_criteria,
            'scheduled_on' => $evidence['scheduled_on'] ?? null,
        ];
        if (in_array($task->category?->code, ['CAL_INT', 'CAL_EXT'], true)) {
            $this->calibrated($item, $control, $actor, $details, $task->calibration_status, $task->due_date?->toDateString(), $evidence);

            return;
        }

        $control->state = 'verification';
        $control->check_after = max($control->check_after, $task->previous_date);
        $this->record($control, $actor, 'maintenance', $details, $evidence['attachment_files'] ?? []);
    }

    /** @param array<string,mixed> $details
     * @param array<string,mixed> $evidence */
    public function calibrated(InventoryItem $item, EquipmentControl $control, User $actor, array $details, ?string $decision, ?string $until, array $evidence): void
    {
        $date = $details['performed_on'];
        if ($item->last_calibration_date?->gt($date) || ($control->latestCalibration()['performed_on'] ?? '') > $date) {
            throw ValidationException::withMessages(['calibration_date' => 'Já existe uma calibração mais recente para este equipamento.']);
        }
        if ($control->state === 'retired' || $control->active_task_id) {
            throw ValidationException::withMessages(['calibration_date' => 'Confirme o estado e a intervenção em curso antes de registar outra calibração.']);
        }
        if ($decision === 'approved' && (! $until || $until <= $date)) {
            throw ValidationException::withMessages(['valid_until' => 'Indique uma validade posterior à execução.']);
        }
        if ($control->active_calibration_job_id && $control->active_calibration_job_id !== ($evidence['job_id'] ?? null)) {
            throw ValidationException::withMessages(['calibration_date' => 'Há outra ordem de calibração interna em curso.']);
        }
        $control->active_calibration_job_id = null;
        $details['as_found_failed'] = (bool) ($evidence['as_found_failed'] ?? false);
        $reviewImpact = $decision === 'rejected' || $details['as_found_failed'];
        if ($reviewImpact && ($evidence['affected_from'] ?? '') > $date) {
            throw ValidationException::withMessages(['affected_from' => 'O início do período não pode ser posterior à calibração.']);
        }
        $details['decision'] = $decision ?? 'pending';
        $details['valid_until'] = $decision === 'approved' ? $until : null;
        $control->calibration_required = true;
        $control->calibration_disposition = $details['decision'];
        $control->certificate_id = $evidence['certificate_id'] ?? null;
        $control->state = $decision === 'approved' ? 'verification' : 'held';
        if ($reviewImpact) {
            $details['impact'] = $this->impact->flag($item, $control, $actor, $evidence['affected_from'] ?? null, $date);
        }
        if (in_array($decision, ['approved', 'rejected'], true) || ($decision === null && ! $item->last_calibration_date && ! $item->next_calibration_date)) {
            abort_unless($item->update([
                'last_calibration_date' => $date, 'next_calibration_date' => $decision === 'rejected' ? $date : $until,
            ]), 409, 'Não foi possível actualizar a calibração do equipamento.');
        }
        $control->check_after = max($control->check_after?->toDateString() ?? $date, $date);
        $this->record($control, $actor, ($evidence['operation'] ?? null) === 'assess' ? 'assess' : 'calibration', $details, $evidence['attachment_files'] ?? []);
    }

    public function voided(CalibrationCertificate $certificate, User $actor, int $lab): void
    {
        $id = EquipmentControl::query()->where('lab_id', $lab)->where('certificate_id', $certificate->id)->value('inventory_item_id');
        if (! $id) {
            return;
        }
        $item = InventoryItem::forLaboratory($lab)->withTrashed()->equipment()->lockForUpdate()->findOrFail($id);
        $control = $this->locked($item);
        if ($control->certificate_id !== $certificate->id) {
            return;
        }
        $control->calibration_disposition = 'voided';
        if (! $control->active_task_id && ! $control->active_calibration_job_id && $control->state !== 'retired') {
            $control->state = 'held';
        }
        $control->check_after = today();
        $this->record($control, $actor, 'void', [
            'certificate' => $certificate->number, 'reason' => $certificate->void_reason,
            'impact' => $this->impact->flag($item, $control, $actor),
        ]);
    }
}
