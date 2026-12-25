<?php

namespace App\Actions;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Services\CalibrationTraceability;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\NonConformityEvidence;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManageCalibrationStandard
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly CalibrationTraceability $trace,
        private readonly NonConformityEvidence $evidence,
    ) {}

    private function actor(int $user, int $lab, string $permission = 'manage_calibration_resources'): User
    {
        $actor = $this->access->operator($user, $lab, $permission);
        abort_unless(! session()->has('impersonate') && $actor->can('view_calibrations'), 403);

        return $actor;
    }

    private function locked(int $lab, int $id): CalibrationStandard
    {
        return CalibrationStandard::where('lab_id', $lab)->lockForUpdate()->findOrFail($id);
    }

    private function certificate(CalibrationStandard $standard, int $id): CalibrationStandardCertificate
    {
        return $standard->certificates()->lockForUpdate()->findOrFail($id)->setRelation('standard', $standard);
    }

    private function checkRevision(CalibrationStandard|CalibrationStandardCertificate $record, ?string $revision): void
    {
        if (! $revision || ! hash_equals($record->revision(), $revision)) {
            throw ValidationException::withMessages(['revision' => 'O registo mudou. Reabra a versão actual e confirme os dados.']);
        }
    }

    /** @param array<string,mixed> $values */
    public function save(int $user, int $lab, ?int $id, ?string $revision, array $values): CalibrationStandard
    {
        return DB::transaction(function () use ($user, $lab, $id, $revision, $values): CalibrationStandard {
            $actor = $this->actor($user, $lab);
            $standard = $id ? $this->locked($lab, $id) : new CalibrationStandard(['lab_id' => $lab, 'created_by_id' => $user]);
            if ($id) {
                $this->checkRevision($standard, $revision);
            }
            if (! $actor->can('view_iequipments')) {
                unset($values['inventory_item_id']);
            }
            $standard->fill($values);
            if ($standard->status === 'active') {
                $standard->status_reason = null;
            }
            if ($id && $standard->certificates()->where('decision', '!=', 'cancelled')->exists()) {
                foreach (['code', 'unit', 'kind', 'discipline', 'serial_number'] as $field) {
                    if ($standard->isDirty($field)) {
                        throw ValidationException::withMessages([$field => 'A identificação e a grandeza ficam fixas com o primeiro certificado.']);
                    }
                }
                if ($standard->getOriginal('inventory_item_id') && $standard->isDirty('inventory_item_id')) {
                    throw ValidationException::withMessages(['inventory_item_id' => 'Este padrão já está associado a um equipamento com historial.']);
                }
            }
            if ($standard->inventory_item_id && $standard->isDirty('inventory_item_id')) {
                $item = InventoryItem::forLaboratory($lab)->equipment()->where('is_reagent', false)
                    ->with('equipmentControl')->lockForUpdate()->find($standard->inventory_item_id);
                if (! $item || $item->equipmentControl?->state === 'retired'
                    || CalibrationStandard::where('lab_id', $lab)->where('inventory_item_id', $item->id)->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                    throw ValidationException::withMessages(['inventory_item_id' => 'Escolha equipamento deste laboratório, em serviço e sem outro padrão associado.']);
                }
                if ($item->serial_number && $standard->serial_number && $item->serial_number !== $standard->serial_number) {
                    throw ValidationException::withMessages(['serial_number' => 'O número de série difere do equipamento escolhido.']);
                }
                $standard->serial_number ??= $item->serial_number;
            }
            if (CalibrationStandard::withTrashed()->where('lab_id', $lab)->where('code', $standard->code)->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['code' => 'O código já está registado neste laboratório.']);
            }
            $standard->save();

            return $standard;
        });
    }

    public function remove(int $user, int $lab, int $id, ?string $revision): void
    {
        DB::transaction(function () use ($user, $lab, $id, $revision): void {
            $this->actor($user, $lab);
            $standard = $this->locked($lab, $id);
            if ($standard->certificates()->exists()) {
                throw ValidationException::withMessages(['standard' => 'Este padrão tem histórico. Retire-o de uso para manter a rastreabilidade.']);
            }
            $this->checkRevision($standard, $revision);
            $standard->delete();
        });
    }

    /** @param array<string,mixed> $values */
    public function submit(int $user, int $lab, int $standardId, ?int $id, string $revision, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $standardId, $id, $revision, $values): void {
            $actor = $this->actor($user, $lab);
            $standard = $this->locked($lab, $standardId);
            $certificate = $id ? $this->certificate($standard, $id) : $standard->certificates()->make()->setRelation('standard', $standard);
            if ($id) {
                $this->assertDraft($certificate);
            }
            $this->checkRevision($id ? $certificate : $standard, $revision);
            if ($standard->status === 'retired') {
                throw ValidationException::withMessages(['origin' => 'Este padrão está retirado de uso.']);
            }
            if ($standard->certificates()->when($id, fn ($q) => $q->whereKeyNot($id))->where('number', $values['number'])->exists()) {
                throw ValidationException::withMessages(['number' => 'O número já consta no historial deste padrão.']);
            }
            abort_if($values['origin'] === 'internal' && ! $actor->can('view_iequipments'), 403);
            $parents = $this->trace->parents($standard, $values);
            $before = $certificate->getRawOriginal();
            $certificate->fill([
                'reference' => null, 'accreditation' => null, 'evidence_reference' => null, 'source_certificate_id' => null, 'notes' => null,
                ...Arr::except($values, ['attachment', 'parent_ids']), 'created_by_id' => $actor->id,
            ]);
            $certificate->forceFill(['decision' => 'pending', 'review_note' => null, 'reviewed_at' => null, 'reviewed_by_id' => null])->save();
            $certificate->parents()->sync($parents);
            $files = $this->evidence->add($certificate, isset($values['attachment']) ? [$values['attachment']] : []);
            $certificate->chain_snapshot = CalibrationTraceability::snapshot($certificate);
            $this->record($certificate, $actor, $before, $id ? 'Corrigiu e reenviou o certificado' : 'Submeteu o certificado para revisão', $files);
        });
    }

    private function assertDraft(CalibrationStandardCertificate $certificate): void
    {
        abort_unless(in_array($certificate->decision, ['pending', 'returned'], true), 422, 'O certificado já integra o historial de rastreabilidade.');
    }

    public function cancel(int $user, int $lab, int $standardId, int $id, ?string $revision): void
    {
        DB::transaction(function () use ($user, $lab, $standardId, $id, $revision): void {
            $actor = $this->actor($user, $lab);
            $certificate = $this->certificate($this->locked($lab, $standardId), $id);
            $this->assertDraft($certificate);
            $this->checkRevision($certificate, $revision);
            $certificate->decision = 'cancelled';
            $this->record($certificate, $actor, $certificate->getRawOriginal(), 'Cancelou o envio para revisão');
        });
    }

    /** @param array{decision:string,review_note:string} $values */
    public function review(int $user, int $lab, int $standardId, int $id, string $revision, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $standardId, $id, $revision, $values): void {
            $actor = $this->actor($user, $lab, 'approve_calibrations');
            $standard = $this->locked($lab, $standardId);
            $certificate = $this->certificate($standard, $id);
            $this->checkRevision($certificate, $revision);
            $before = $certificate->getRawOriginal();
            if ($certificate->decision !== 'pending' || $this->trace->independentReviewerRequired($actor, $lab, $certificate->created_by_id)) {
                throw ValidationException::withMessages(['decision' => 'A revisão deve ser feita por outra pessoa autorizada num certificado pendente.']);
            }
            $approved = $values['decision'] === 'approved';
            if ($approved) {
                $input = [
                    ...$certificate->only(['origin', 'number', 'issuer', 'source_certificate_id', 'coverage_factor', 'values']),
                    'calibrated_at' => $certificate->calibrated_at->toDateString(), 'due_at' => $certificate->due_at->toDateString(),
                    'parent_ids' => $certificate->parents()->get()->modelKeys(),
                ];
                if ($standard->status === 'retired' || $input['parent_ids'] !== $this->trace->parents($standard, $input)
                    || CalibrationTraceability::snapshot($certificate) != $certificate->chain_snapshot) {
                    throw ValidationException::withMessages(['decision' => 'A origem mudou desde a submissão. Devolva para correcção.']);
                }
                $files = collect(last($certificate->events)['files'] ?? []);
                foreach ($files as $file) {
                    $this->evidence->verified($certificate, $files, $file['id']);
                }
            }
            $certificate->forceFill([...$values, 'reviewed_at' => now(), 'reviewed_by_id' => $actor->id]);
            $certificate->chain_snapshot = CalibrationTraceability::snapshot($certificate);
            $this->record($certificate, $actor, $before, $approved ? 'Aprovou o certificado' : 'Devolveu o certificado para correcção');
        });
    }

    /** @param array<string,mixed> $before
     * @param list<array<string,mixed>> $files */
    private function record(CalibrationStandardCertificate $certificate, User $actor, array $before, string $title, array $files = []): void
    {
        $certificate->events = [...($certificate->events ?? []), [
            'at' => now()->toIso8601String(), 'by' => $actor->name, 'user_id' => $actor->id, 'title' => $title,
            'decision' => $certificate->decision, 'note' => $certificate->review_note, 'files' => $files,
        ]];
        $certificate->save();
        ISOActivityLog::recordQualityChange($certificate->refresh(), $actor, $certificate->decision, $title, $before);
    }
}
