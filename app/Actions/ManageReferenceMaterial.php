<?php

namespace App\Actions;

use App\Models\ISOActivityLog;
use App\Models\ReferenceMaterialCertificate;
use App\Models\User;
use App\Services\CalibrationTraceUsage;
use App\Services\InventoryAvailability;
use App\Services\InventoryLotRegister;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\NonConformityEvidence;
use App\Services\ReagentRegister;
use App\Services\ReagentTraceability;
use App\Services\ReferenceMaterialRegister;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManageReferenceMaterial
{
    public function __construct(
        private readonly InventoryLotRegister $lots,
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly CalibrationTraceUsage $trace,
        private readonly NonConformityEvidence $evidence,
        private readonly ControlInventoryLot $control,
    ) {}

    private function actor(int $lab, int $user, bool $review, bool $references = false): User
    {
        abort_if(session()->has('impersonate'), 403);
        $actor = $this->access->operator($user, $lab, $review ? 'approve_calibrations' : 'edit_inventory');
        abort_unless($review ? ReferenceMaterialRegister::reviewer($actor) : ReagentRegister::readable($actor), 403);
        abort_if($references && ! $actor->can('view_calibrations'), 403);

        return $actor;
    }

    /** @return array<string,mixed> */
    private function context(int $lab, User $actor, int $batch, string $revision): array
    {
        $context = $this->lots->context($lab, $actor, $batch, true);
        $root = $context['root'];
        abort_unless($root->is_reference_material, 404);
        if (! hash_equals($context['revision'], $revision)) {
            throw ValidationException::withMessages(['revision' => 'O lote, o saldo ou o certificado mudou. Actualize a ficha antes de continuar.']);
        }
        $context['current'] = ReferenceMaterialCertificate::where('lab_id', $lab)->where('batch_id', $root->id)
            ->orderByDesc('version')->lockForUpdate()->first();
        abort_unless($root->material_certificate_id === $context['current']?->id, 409);

        return $context;
    }

    /** @param list<int> $ids
     * @return list<array<string,mixed>> */
    private function snapshot(int $lab, array $ids, string $day): array
    {
        return $ids ? $this->trace->resolve($lab, $ids, $day)->map(fn (array $ref): array => [
            'id' => $ref['certificate']['id'], 'code' => $ref['code'], 'number' => $ref['certificate']['number'],
            'version' => $ref['version'], 'chain' => $ref['chain'], 'used_on' => $day,
        ])->values()->all() : [];
    }

    /** @param array<string,mixed> $values */
    public function submit(int $lab, int $user, int $batch, string $revision, array $values): void
    {
        DB::transaction(function () use ($lab, $user, $batch, $revision, $values): void {
            $ids = array_map('intval', $values['reference_ids'] ?? []);
            $actor = $this->actor($lab, $user, false, (bool) $ids);
            $context = $this->context($lab, $actor, $batch, $revision);
            $root = $context['root'];
            $current = $context['current'];
            if (! ReferenceMaterialRegister::canSubmit($context, $current)) {
                throw ValidationException::withMessages(['revision' => 'O lote não admite uma nova submissão neste estado.']);
            }
            if (mb_strtolower($root->batch_number) !== mb_strtolower($values['producer_lot'])) {
                throw ValidationException::withMessages(['producer_lot' => 'O lote declarado no documento deve coincidir com o lote recebido.']);
            }
            $certificate = new ReferenceMaterialCertificate(Arr::only($values, (new ReferenceMaterialCertificate)->getFillable()));
            $certificate->forceFill([
                'lab_id' => $lab, 'batch_id' => $root->id, 'created_by_id' => $actor->id, 'decision' => 'pending',
                'version' => ($current?->version ?? 0) + 1, 'chain_snapshot' => $this->snapshot($lab, $ids, today()->toDateString()),
            ]);
            $this->persist($certificate);
            $certificate->files = $this->evidence->add($certificate, isset($values['attachment']) ? [$values['attachment']] : []);
            $this->persist($certificate);
            $this->record($context, $actor, $certificate, 'Submeteu o documento para verificação', []);
            $this->actor($lab, $user, false, (bool) $ids);
        });
    }

    /** @param array<string,mixed> $values */
    public function review(int $lab, int $user, int $batch, int $id, string $revision, array $values): void
    {
        DB::transaction(function () use ($lab, $user, $batch, $id, $revision, $values): void {
            $actor = $this->actor($lab, $user, true);
            $context = $this->context($lab, $actor, $batch, $revision);
            $certificate = $context['current'];
            abort_unless($certificate && $certificate->id === $id, 404);
            $before = $certificate->getRawOriginal();
            $decision = $values['decision'];
            if ($decision === 'withdrawn') {
                if ($certificate->decision !== 'approved') {
                    throw ValidationException::withMessages(['decision' => 'Só pode retirar um certificado verificado.']);
                }
                $certificate->withdrawal = [
                    'at' => now()->toIso8601String(), 'by' => $actor->name, 'user_id' => $actor->id, 'reason' => $values['review_note'],
                ];
                $description = 'Retirou o certificado e suspendeu a utilização do lote';
            } else {
                if ($certificate->decision !== 'pending' || ReferenceMaterialRegister::independent($actor, $certificate)) {
                    throw ValidationException::withMessages(['decision' => 'A verificação requer um documento pendente e outro responsável autorizado quando disponível.']);
                }
                if ($decision === 'approved') {
                    $this->verify($context, $certificate, $actor, $values);
                }
                $certificate->forceFill([
                    'review_note' => $values['review_note'], 'reviewed_at' => now(), 'reviewed_by_id' => $actor->id,
                ]);
                $description = $decision === 'approved' ? 'Verificou o certificado' : 'Devolveu o documento para correcção';
            }
            $certificate->decision = $decision;
            $this->persist($certificate);
            $this->record($context, $actor, $certificate, $description, $before);
            if ($decision === 'withdrawn') {
                ReagentTraceability::flagSource($context['root'], $actor);
            }
            if ($decision === 'approved' && ($values['release'] ?? false)) {
                $latest = $this->lots->context($lab, $actor, $batch, true);
                $this->control->execute($lab, $user, $batch, [
                    'revision' => $latest['revision'], 'operation' => 'release', 'reason' => $certificate->review_note,
                    'evidence' => $certificate->reference(),
                ]);
            }
            $this->actor($lab, $user, true);
        });
    }

    /** @param array<string,mixed> $context
     * @param array<string,mixed> $values */
    private function verify(array $context, ReferenceMaterialCertificate $certificate, User $actor, array $values): void
    {
        $lot = $context['lot'];
        $expiry = InventoryAvailability::expiry($lot->inventory->item, $lot);
        if ($lot->release_state !== 'held' || $lot->inventory->item->trashed() || $lot->inventory->warehouse->trashed()
            || ($expiry && $expiry < today()->toDateString()) || $certificate->expires_on->lt(today())) {
            throw ValidationException::withMessages(['decision' => 'Confirme a validade do documento e do lote em quarentena.']);
        }
        foreach (ReferenceMaterialCertificate::CHECKS as $field => $text) {
            if (! filter_var($values[$field] ?? null, FILTER_VALIDATE_BOOLEAN)) {
                throw ValidationException::withMessages([$field => 'Confirme este ponto da verificação.']);
            }
        }
        $ids = array_column($certificate->chain_snapshot, 'id');
        $day = $certificate->created_at->toDateString();
        if ($this->snapshot($lot->lab_id, $ids, $day) != $certificate->chain_snapshot) {
            throw ValidationException::withMessages(['decision' => 'A cadeia de rastreabilidade mudou. Devolva o documento para correcção.']);
        }
        $files = collect($certificate->files);
        abort_if($files->isEmpty() && blank($certificate->evidence_reference), 409);
        foreach ($files as $file) {
            $this->evidence->verified($certificate, $files, $file['id']);
        }
        $certificate->checks = ReferenceMaterialCertificate::CHECKS;
        $this->trace->record($lot->lab_id, $ids, $actor->id, $day, [
            'material_certificate_id' => $certificate->id, 'purpose' => 'Verificação de material de referência · '.$certificate->reference(),
        ]);
    }

    /** Compare persisted values with the submitted evidence, preserving list order and precise decimal strings. */
    private function persist(ReferenceMaterialCertificate $certificate): void
    {
        $expected = Arr::except($certificate->attributesToArray(), ['updated_at']);
        abort_unless($certificate->save(), 409);
        $stored = Arr::only($certificate->refresh()->attributesToArray(), array_keys($expected));
        if (Arr::sortRecursive(Arr::dot($stored)) !== Arr::sortRecursive(Arr::dot($expected))) {
            throw ValidationException::withMessages(['history' => 'O documento guardado difere dos dados confirmados. A alteração foi anulada.']);
        }
    }

    /** @param array<string,mixed> $context
     * @param array<string,mixed> $before */
    private function record(array $context, User $actor, ReferenceMaterialCertificate $certificate, string $title, array $before): void
    {
        ISOActivityLog::recordQualityChange($certificate, $actor, $certificate->decision, $title, $before);
        foreach ($context['family'] as $part) {
            if ($part->release_state !== 'withdrawn') {
                $part->release_state = 'held';
            }
            $part->material_certificate_id = $certificate->id;
            $part->material_released_on = null;
            $previous = $part->expiry_date?->toDateString();
            if ($certificate->decision === 'approved' && (! $previous || $part->expiry_date->gt($certificate->expires_on))) {
                $part->expiry_date = $certificate->expires_on;
            }
            $part->recordDecision($actor, 'material_'.$certificate->decision, $title.' · '.$certificate->number, [
                'evidence' => $certificate->reference(), 'previous_expiry' => $previous,
            ]);
            abort_unless($part->save(), 409);
        }
        if ($certificate->getRawOriginal() !== $certificate->fresh()?->getRawOriginal()) {
            throw ValidationException::withMessages(['history' => 'O documento foi alterado durante o registo da decisão.']);
        }
    }
}
