<?php

namespace App\Actions;

use App\Models\InventoryItemSupplier;
use App\Models\InventorySupplierAssessment;
use App\Models\ISOActivityLog;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\NonConformityEvidence;
use App\Services\SupplierMonitoring;
use App\Support\SupplierAssessmentNotifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManageSupplierAssessment
{
    private const EVENTS = [
        'draft' => 'Guardou a preparação', 'submit' => 'Enviou para decisão', 'decide' => 'Registou a decisão',
        'return' => 'Devolveu para correcção', 'cancel' => 'Cancelou a preparação', 'hold' => 'Suspendeu a qualificação',
        'implement' => 'Registou as medidas tomadas', 'verify' => 'Verificou a eficácia', 'revise' => 'Pediu novas medidas',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly SupplierMonitoring $monitoring,
        private readonly SupplierAssessmentNotifier $notifier,
        private readonly NonConformityEvidence $evidence,
    ) {}

    private function actor(int $lab, int $user, string|array $permission): User
    {
        $actor = $this->access->operator($user, $lab, 'view_isuppliers');
        abort_unless(! session()->has('impersonate') && $actor->canAny((array) $permission), 403);

        return $actor;
    }

    /** @return Collection<int,User> */
    public function reviewers(int $lab): Collection
    {
        return $this->ownership->eligibleUsers($lab)->with(['roles.permissions', 'permissions'])->orderBy('name')->get()
            ->filter(fn (User $actor): bool => $actor->can('view_isuppliers') && $actor->can('edit_isuppliers'))->values();
    }

    private function owner(int $lab, int $id): void
    {
        $owner = $this->ownership->eligibleUsers($lab)->lockForUpdate()->find($id);
        if (! $owner || ! $owner->can('view_isuppliers') || ! $owner->can('edit_isuppliers')) {
            throw ValidationException::withMessages(['owner_id' => 'Escolha uma pessoa autorizada a acompanhar fornecedores neste laboratório.']);
        }
    }

    private function current(int $lab, int $supplier): ?InventorySupplierAssessment
    {
        return InventorySupplierAssessment::where('lab_id', $lab)->where('inventory_item_supplier_id', $supplier)
            ->decisions()->latest('assessment_date')->latest('id')->lockForUpdate()->first();
    }

    private function locked(int $lab, int $supplier, int $id, string $revision): InventorySupplierAssessment
    {
        $assessment = InventorySupplierAssessment::where('lab_id', $lab)->where('inventory_item_supplier_id', $supplier)
            ->lockForUpdate()->findOrFail($id);
        if (! hash_equals($assessment->revision(), $revision)) {
            throw ValidationException::withMessages(['revision' => 'Esta avaliação mudou. Reabra a ficha para continuar.']);
        }

        return $assessment;
    }

    /** @param array<string,mixed> $values */
    public function save(int $user, int $lab, ?int $id, array $values): InventorySupplierAssessment
    {
        return DB::transaction(function () use ($user, $lab, $id, $values): InventorySupplierAssessment {
            $permission = $id ? ['add_isuppliers', 'edit_isuppliers'] : 'add_isuppliers';
            $actor = $this->actor($lab, $user, $permission);
            $supplier = InventoryItemSupplier::lockForUpdate()->findOrFail($values['inventory_item_supplier_id']);
            $op = $values['operation'] ?? 'draft';
            $current = $this->current($lab, $supplier->id);
            if (isset($values['operation']) && ($values['previous_revision'] ?? null) !== $current?->revision()) {
                throw ValidationException::withMessages(['revision' => 'A qualificação em vigor mudou. Confirme a decisão antes de reavaliar.']);
            }
            if ($id) {
                $assessment = $this->locked($lab, $supplier->id, $id, $values['revision']);
                if ($assessment->assessed_by_user_id !== $user) {
                    $permission = 'edit_isuppliers';
                    abort_unless($actor->can($permission), 403);
                }
                if (! in_array($assessment->phase, ['draft', 'returned'], true)) {
                    throw ValidationException::withMessages(['revision' => 'Apenas os rascunhos e as avaliações devolvidas podem ser alterados.']);
                }
            } else {
                if (InventorySupplierAssessment::where('lab_id', $lab)->where('inventory_item_supplier_id', $supplier->id)
                    ->whereIn('phase', InventorySupplierAssessment::WORK)->exists()) {
                    throw ValidationException::withMessages(['inventory_item_supplier_id' => 'Já existe uma avaliação em curso. Continue na ficha do fornecedor.']);
                }
                $assessment = new InventorySupplierAssessment(['lab_id' => $lab, 'inventory_item_supplier_id' => $supplier->id]);
            }
            if ($current && $current->assessment_date->toDateString() > $values['assessment_date']) {
                throw ValidationException::withMessages(['assessment_date' => 'A reavaliação não pode anteceder a decisão em vigor.']);
            }
            if (! empty($values['owner_id'])) {
                $this->owner($lab, (int) $values['owner_id']);
            }
            $before = $assessment->getRawOriginal();
            $retained = ($values['keep_files'] ?? false) ? ($assessment->evidence_snapshot['files'] ?? []) : [];
            if (count($retained) + count($values['attachments'] ?? []) > 5) {
                throw ValidationException::withMessages(['attachments' => 'Conserve até cinco documentos por avaliação.']);
            }
            $scores = collect(Arr::only($values, array_keys(InventorySupplierAssessment::SCORES)))->filter();
            $assessment->fill([
                ...array_fill_keys(['department_id', 'owner_id', 'next_review_at', 'scope_notes', 'supply_scopes', 'evidence_reference',
                    'strengths', 'gaps', 'corrective_actions', 'follow_up_actions', 'follow_up_due_at', 'notes', ...array_keys(InventorySupplierAssessment::SCORES)], null),
                ...Arr::except($values, ['attachments', 'revision', 'context_lab_id', 'previous_revision', 'operation', 'keep_files']),
                'assessed_by_user_id' => $user, 'approved_supplier' => false, 'is_active' => false,
                'total_score' => (int) round(($scores->avg() ?? 0) * 20),
            ]);
            $assessment->phase = $op === 'submit' ? 'pending' : 'draft';
            $assessment->previous_id = $current?->id;
            $assessment->review_note = null;
            abort_unless($assessment->save(), 409);
            $files = $this->evidence->add($assessment, $values['attachments'] ?? []);
            $assessment->evidence_snapshot = [
                ...$this->monitoring->snapshot($lab, $supplier, $current), 'files' => [...$retained, ...$files],
            ];
            $this->record($assessment, $actor, $op, $before, $values['evidence_reference'] ?? null, $files);
            $this->actor($lab, $user, $permission);
            if ($op === 'submit') {
                $this->notifier->notifyReview($assessment, $actor, $this->reviewers($lab));
            } elseif (! isset($values['operation'])) {
                $this->notifier->notifySensitiveAssessment($assessment, $actor);
            }

            return $assessment;
        });
    }

    /** @param array<string,mixed> $values */
    public function transition(int $user, int $lab, InventorySupplierAssessment $target, array $values): void
    {
        DB::transaction(function () use ($user, $lab, $target, $values): void {
            $op = $values['operation'];
            $permission = $op === 'cancel' ? 'delete_isuppliers' : 'edit_isuppliers';
            $actor = $this->actor($lab, $user, $permission);
            $supplier = InventoryItemSupplier::withTrashed()->lockForUpdate()->findOrFail($target->inventory_item_supplier_id);
            $active = $this->current($lab, $supplier->id);
            $record = $this->locked($lab, $supplier->id, $target->id, $values['revision']);
            $before = $record->getRawOriginal();
            $note = $values['reason'] ?? null;
            if ($op === 'cancel' && in_array($record->phase, ['draft', 'returned'], true)) {
                $record->phase = 'cancelled';
            } elseif (in_array($op, ['return', 'decide'], true) && $record->phase === 'pending') {
                $this->independent($actor, $lab, $record->assessed_by_user_id);
                if ($op === 'return') {
                    $record->phase = 'returned';
                } else {
                    $this->decide($record, $actor, $supplier, $active);
                }
                $record->review_note = $note;
            } elseif ($op === 'hold' && $active?->is($record) && ! $record->held_at && in_array($record->status, ['approved', 'conditional'], true)) {
                $record->held_at = now();
                $record->hold_reason = $note;
            } elseif ($op === 'implement' && $record->action_state === 'open') {
                $record->followed_by_id = $actor->id;
                $record->action_state = 'verification';
            } elseif (in_array($op, ['verify', 'revise'], true) && $record->action_state === 'verification') {
                $this->independent($actor, $lab, $record->followed_by_id);
                if ($op === 'verify') {
                    if (in_array($record->id, $this->awaitingCases($lab, $supplier->id), true)) {
                        throw ValidationException::withMessages(['operation' => 'Verifique primeiro a eficácia das não conformidades desta avaliação.']);
                    }
                    $this->verifyFiles($record, collect($record->history)->where('operation', 'implement')->last()['files']);
                }
                $record->action_state = $op === 'verify' ? 'verified' : 'open';
            } else {
                throw ValidationException::withMessages(['operation' => 'A acção não corresponde à etapa actual.']);
            }
            $files = $this->evidence->add($record, $values['attachments'] ?? []);
            $this->record($record, $actor, $op, $before, $note, $files);
            $this->actor($lab, $user, $permission);
            if (in_array($op, ['decide', 'hold', 'return', 'revise', 'verify'], true)) {
                $this->notifier->notifyOutcome($record, $actor, $op);
            }
            if ($op === 'implement') {
                $this->notifier->notifyReview($record, $actor, $this->reviewers($lab));
            }
        });
    }

    private function independent(User $actor, int $lab, ?int $author): void
    {
        if ($author === $actor->id && $this->reviewers($lab)->contains(fn (User $other): bool => $other->id !== $actor->id)) {
            throw ValidationException::withMessages(['operation' => 'Peça a outra pessoa autorizada para verificar este trabalho.']);
        }
    }

    /** @return list<int> */
    public function awaitingCases(int $lab, int $supplier): array
    {
        return VAPNonConformity::where('lab_id', $lab)->where('qualification_supplier_id', $supplier)
            ->whereNotNull('supplier_assessment_id')->awaitingVerification()
            ->distinct()->pluck('supplier_assessment_id')->all();
    }

    /** @param array<string,int|null>|null $metrics */
    public function decisionIssue(InventorySupplierAssessment $record, InventoryItemSupplier $supplier, ?InventorySupplierAssessment $active, ?array $metrics = null): ?string
    {
        $snapshot = $record->evidence_snapshot;
        $actual = $this->monitoring->snapshot($record->lab_id, $supplier, $active, $metrics);
        if ($supplier->trashed() || $record->previous_id !== $active?->id
            || Arr::except($snapshot, ['on', 'files']) != Arr::except($actual, ['on'])) {
            return 'Os dados do fornecedor, a qualificação ou o desempenho mudaram. Devolva para actualizar as evidências.';
        }
        if ($record->next_review_at?->lte(today()) || $record->follow_up_due_at?->lt(today())) {
            return 'Os prazos já não são válidos. Devolva para correcção.';
        }
        if (in_array($record->status, ['approved', 'conditional'], true)) {
            if ($actual['metrics']['critical'] || ($record->status === 'approved' && $actual['metrics']['serious'])) {
                return 'Há não conformidades graves sem eficácia verificada. Trate-as ou reveja a proposta e as restrições.';
            }
            if (InventorySupplierAssessment::where('lab_id', $record->lab_id)->where('inventory_item_supplier_id', $supplier->id)
                ->whereIn('action_state', ['open', 'verification'])->exists()) {
                return 'Verifique a eficácia das medidas anteriores antes de renovar a autorização.';
            }
        }

        return null;
    }

    private function decide(InventorySupplierAssessment $record, User $actor, InventoryItemSupplier $supplier, ?InventorySupplierAssessment $active): void
    {
        if ($issue = $this->decisionIssue($record, $supplier, $active)) {
            throw ValidationException::withMessages(['operation' => $issue]);
        }
        $this->owner($record->lab_id, $record->owner_id);
        $this->verifyFiles($record, $record->evidence_snapshot['files']);
        $record->phase = 'decided';
        $record->approved_supplier = $record->status === 'approved';
        $record->is_active = true;
        $record->reviewed_by_id = $actor->id;
        $record->reviewed_at = now();
        $record->action_state = $record->follow_up_actions ? 'open' : null;
    }

    /** @param list<array<string,mixed>> $files */
    private function verifyFiles(InventorySupplierAssessment $record, array $files): void
    {
        $manifest = collect($files);
        foreach ($files as $file) {
            $this->evidence->verified($record, $manifest, $file['id']);
        }
    }

    /** @param array<string,mixed> $before
     * @param list<array<string,mixed>> $files */
    private function record(InventorySupplierAssessment $assessment, User $actor, string $op, array $before, ?string $note, array $files): void
    {
        $assessment->history = [...($assessment->history ?? []), [
            'at' => now()->toIso8601String(), 'by' => $actor->name, 'user_id' => $actor->id, 'operation' => $op,
            'title' => self::EVENTS[$op], 'note' => $note, 'files' => $files,
            'status' => $assessment->status, 'score' => $assessment->total_score, 'phase' => $assessment->phase,
        ]];
        abort_unless($assessment->save(), 409);
        ISOActivityLog::recordQualityChange($assessment->refresh(), $actor, $op, self::EVENTS[$op], $before, $note);
    }
}
