<?php

namespace App\Actions;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\CalibrationQualityLinks;
use App\Services\CalibrationTraceability;
use App\Services\CalibrationTraceUsage;
use App\Services\EquipmentImpact;
use App\Services\EquipmentLinks;
use App\Services\EquipmentServiceHistory;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\ReagentTraceability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HandleCalibrationTraceIssue
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly CalibrationTraceUsage $usage,
        private readonly CalibrationTraceability $trace,
        private readonly EquipmentServiceHistory $history,
        private readonly EquipmentLinks $links,
        private readonly EquipmentImpact $impact,
    ) {}

    private function actor(int $user, int $lab, string $operation): User
    {
        $actor = $this->access->operator($user, $lab, 'view_calibrations');
        abort_unless(! session()->has('impersonate') && match ($operation) {
            'return', 'verify' => $actor->can('approve_calibrations'),
            'open' => $actor->canAny(['approve_calibrations', 'manage_calibration_resources']),
            default => $actor->can('manage_calibration_resources'),
        }, 403);

        return $actor;
    }

    /** @param array<string,mixed> $values */
    public function alert(int $user, int $lab, int $id, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $id, $values): void {
            $actor = $this->actor($user, $lab, 'open');
            $certificate = CalibrationStandardCertificate::whereHas('standard', fn (Builder $q) => $q->where('lab_id', $lab))
                ->with('standard')->lockForUpdate()->findOrFail($id);
            if (! hash_equals($certificate->revision(), $values['revision'])
                || ! in_array($certificate->decision, CalibrationStandardCertificate::ACCEPTED, true)
                || $certificate->issues()->whereNull('verified_at')->exists()) {
                throw ValidationException::withMessages(['revision' => 'O certificado mudou ou já tem uma investigação aberta.']);
            }
            $this->owner($lab, $values['owner_id']);
            $this->open($certificate, $actor, $values);
        });
    }

    /** An amended or voided in-house certificate cannot continue to support another standard. */
    public function sourceInvalidated(CalibrationCertificate $source, User $actor): void
    {
        $references = CalibrationStandardCertificate::where('source_certificate_id', $source->id)
            ->whereHas('standard', fn (Builder $q) => $q->where('lab_id', $source->lab_id))->with('standard')
            ->whereIn('decision', CalibrationStandardCertificate::ACCEPTED)
            ->whereDoesntHave('issues', fn (Builder $q) => $q->whereNull('verified_at'))->orderBy('id')->lockForUpdate()->get();
        foreach ($references as $certificate) {
            $this->open($certificate, $actor, [
                'owner_id' => $actor->id, 'due_on' => null,
                'reason' => 'O certificado de origem '.$source->number.' foi '.($source->status === 'voided' ? 'anulado' : 'substituído').'. Confirme os efeitos nos trabalhos dependentes.',
            ]);
        }
    }

    private function owner(int $lab, int $id): void
    {
        $owner = $this->ownership->eligibleUsers($lab)->lockForUpdate()->find($id);
        if (! $owner || ! $owner->can('view_calibrations') || ! $owner->can('manage_calibration_resources')) {
            throw ValidationException::withMessages(['owner_id' => 'Escolha uma pessoa responsável pelos padrões neste laboratório.']);
        }
    }

    /** @param array<string,mixed> $values */
    private function open(CalibrationStandardCertificate $certificate, User $actor, array $values): void
    {
        $lab = $certificate->lab_id;
        $affected = $this->usage->affected($certificate);
        $items = InventoryItem::forLaboratory($lab)->equipment()->withTrashed()->whereKey(array_keys($affected['equipment']))
            ->orderBy('id')->lockForUpdate()->get();
        $controls = [];
        $affected['results'] = [];
        foreach ($items as $item) {
            $control = $this->history->locked($item);
            $review = $this->impact->trace($item, $control, $actor, $affected['equipment'][$item->id]);
            $exposure = ReagentTraceability::equipmentExposure($lab, $item->id, $review['windows']);
            $affected['lots'] = [...$affected['lots'], ...$review['lots'], ...$exposure['lots']];
            $affected['reagents'] = [...$affected['reagents'], ...$exposure['reagents']];
            $affected['results'] = [...$affected['results'], ...$review['impact']['result_ids']];
            if ($control->state === 'retired' || $item->trashed()) {
                continue;
            }
            if (! $control->active_task_id && ! $control->active_calibration_job_id) {
                $control->state = 'held';
            }
            $control->check_after = today();
            $controls[] = [$control, $review['impact']];
        }
        $affected['lots'] = array_values(array_unique($affected['lots']));
        $affected['reagents'] = array_values(array_unique($affected['reagents']));
        $issue = new CalibrationTraceIssue([
            'lab_id' => $lab, 'reference_id' => $certificate->id, 'state' => 'open', 'affected' => $affected,
            ...Arr::only($values, ['owner_id', 'due_on', 'reason']),
        ]);
        $this->record($issue, $actor, 'open', $values['reason']);
        foreach ($controls as [$control, $impact]) {
            $link = $this->links->insert($control, $actor, 'calibration_trace', $issue->id, 'Avaliar o impacto da cadeia de calibração.', false);
            $this->history->record($control, $actor, 'trace', ['link_id' => $link, 'impact' => $impact]);
        }
        CalibrationQualityLinks::flag($issue);
        ReagentTraceability::flagIssue($issue, $actor);
    }

    /** @param array<string,mixed> $values */
    public function work(int $user, int $lab, int $id, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $id, $values): void {
            $op = $values['operation'];
            $actor = $this->actor($user, $lab, $op);
            $issue = CalibrationTraceIssue::where('lab_id', $lab)->lockForUpdate()->findOrFail($id);
            if ($issue->verified_at || ! hash_equals($issue->revision(), $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Esta investigação mudou ou já está verificada. Actualize o registo.']);
            }
            if ($op === 'link') {
                abort_unless($actor->can('view_occurrences') && $actor->can('edit_occurrences'), 403);
                $case = VAPNonConformity::where('lab_id', $lab)->whereIn('status', ['opened', 'in_progress'])
                    ->whereNull('verified_at')->lockForUpdate()->find($values['non_conformity_id']);
                if (! $case || $case->workflow_revision !== (int) $values['case_revision'] || $issue->non_conformity_id) {
                    throw ValidationException::withMessages(['non_conformity_id' => 'Escolha um dossier em aberto e confirme a ligação actual.']);
                }
                $issue->non_conformity_id = $case->id;
            } elseif ($op === 'assign') {
                $this->owner($lab, $values['owner_id']);
                $issue->fill(Arr::only($values, ['owner_id', 'due_on']));
            } elseif ($op === 'assess' && $issue->state === 'open') {
                $issue->assessment = $values['assessment'];
                $issue->assessed_by_id = $actor->id;
                $issue->disposition = $values['disposition'];
                $issue->state = 'verification';
            } elseif (in_array($op, ['return', 'verify'], true) && $issue->state === 'verification') {
                if ($this->trace->independentReviewerRequired($actor, $lab, $issue->assessed_by_id)) {
                    throw ValidationException::withMessages(['operation' => 'Peça a outra pessoa autorizada para verificar a avaliação.']);
                }
                if ($op === 'return') {
                    $issue->state = 'open';
                } else {
                    $this->verify($issue, $actor, $values['verification']);
                }
            } else {
                throw ValidationException::withMessages(['operation' => 'Esta acção não corresponde à etapa actual.']);
            }
            $this->record($issue, $actor, $op, $values['reason'] ?? $values['assessment'] ?? $values['verification']);
        });
    }

    private function verify(CalibrationTraceIssue $issue, User $actor, string $verification): void
    {
        $certificate = $issue->certificate()->with(['standard', 'source'])->lockForUpdate()->firstOrFail();
        abort_unless($certificate->lab_id === $issue->lab_id, 404);
        if ($issue->disposition === 'withdraw') {
            if (! $issue->non_conformity_id) {
                throw ValidationException::withMessages(['operation' => 'Associe uma não conformidade antes de confirmar a retirada.']);
            }
            if (CalibrationCertificate::where('lab_id', $issue->lab_id)->whereKey($issue->affected['issued'])->where('status', 'issued')->exists()) {
                throw ValidationException::withMessages(['operation' => 'Corrija ou anule os certificados emitidos afectados antes de confirmar a retirada.']);
            }
            $before = $certificate->getRawOriginal();
            $certificate->decision = 'withdrawn';
            $certificate->events = [...$certificate->events, [
                'decision' => 'withdrawn', 'at' => now()->toIso8601String(), 'title' => 'Retirou o certificado · '.$issue->reference(),
                'by' => $actor->name, 'user_id' => $actor->id, 'note' => $verification, 'files' => [],
            ]];
            $certificate->save();
            ISOActivityLog::recordQualityChange($certificate, $actor, 'withdrawn', 'Retirou o certificado', $before, $verification);
        } elseif ($certificate->source_certificate_id && ($certificate->source?->status !== 'issued' || ! $certificate->source->isIntact())) {
            throw ValidationException::withMessages(['operation' => 'A origem já não é válida. Devolva a avaliação e retire o certificado.']);
        }
        $issue->state = 'verified';
        $issue->verified_at = now();
        $issue->verified_by_id = $actor->id;
        $issue->verification = $verification;
    }

    /** @param array<string,mixed> $source */
    public function attachCase(User $actor, VAPNonConformity $case, array $source): void
    {
        abort_unless($actor->can('view_calibrations') && $actor->can('manage_calibration_resources'), 403);
        $issue = CalibrationTraceIssue::where('lab_id', $case->lab_id)->lockForUpdate()->findOrFail($source['id']);
        if ($issue->verified_at || $issue->non_conformity_id || ! hash_equals($issue->revision(), $source['revision'])) {
            throw ValidationException::withMessages(['source' => 'A investigação já mudou. Confirme a ligação no padrão.']);
        }
        $issue->non_conformity_id = $case->id;
        $this->record($issue, $actor, 'link', 'Dossier criado a partir da investigação de rastreabilidade.');
    }

    private function record(CalibrationTraceIssue $issue, User $actor, string $op, string $note): void
    {
        $before = $issue->getRawOriginal();
        $issue->events = [...($issue->events ?? []), [
            'at' => now()->toIso8601String(), 'by' => $actor->name, 'user_id' => $actor->id, 'operation' => $op,
            'title' => CalibrationTraceIssue::EVENTS[$op], 'note' => $note, 'disposition' => $issue->disposition,
        ]];
        abort_unless($issue->save(), 409);
        ISOActivityLog::recordQualityChange($issue->refresh(), $actor, $op, CalibrationTraceIssue::EVENTS[$op], $before, $note);
    }
}
