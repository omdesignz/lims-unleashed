<?php

namespace App\Support;

use App\Models\InventoryItemSupplier;
use App\Models\InventorySupplierAssessment;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SupplierAssessmentNotifier
{
    public function __construct(private readonly NotificationTemplateService $templates, private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function notifyDeviation(VAPNonConformity $case, User $sender): void
    {
        if (! $case->qualification_supplier_id || ! in_array($case->severity, ['critical', 'high'], true)
            || $case->verified_at || $case->status === 'closed') {
            return;
        }

        $lab = $case->lab_id;
        $supplierId = $case->qualification_supplier_id;
        $severity = $case->severity;
        $event = $this->deviationEvent($case);
        DB::afterCommit(function () use ($lab, $supplierId, $sender, $severity, $event): void {
            try {
                $supplier = InventoryItemSupplier::find($supplierId);
                if (! $supplier) {
                    return;
                }
                $critical = $severity === 'critical';
                [$managers, $others] = $this->stakeholders($lab)->reject(fn (User $u): bool => $u->is($sender))
                    ->partition(fn (User $u): bool => $u->can('view_isuppliers') && $u->can('edit_isuppliers'));
                $context = [
                    'lab_id' => $lab, 'supplier_id' => $supplierId, 'supplier_name' => $supplier->name, 'severity' => $severity, 'event' => $event,
                    'detail' => $critical ? 'Desvio crítico. Novas compras e intervenções bloqueadas até à verificação de eficácia.'
                        : 'Desvio grave por verificar. Reveja as condições de fornecimento antes de renovar a qualificação.',
                ];
                if ($managers->isNotEmpty()) {
                    $this->templates->notify($managers, 'inventory.supplier_deviation', [
                        ...$context, 'document_url' => route('supplier-assessments.show', ['supplier' => $supplierId, 'activity' => 'unresolved']),
                    ]);
                }
                $buyers = $others->filter(fn (User $reader): bool => $reader->can('view_iorders'));
                if ($critical && $buyers->isNotEmpty()) {
                    $this->templates->notify($buyers, 'inventory.supplier_deviation', [
                        ...$context, 'procurement' => true, 'document_url' => route('vap-inventory.orders.index', ['supplier_id' => $supplierId]),
                    ]);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function deviationEvent(VAPNonConformity $case): string
    {
        return hash('sha256', $case->id.':'.$case->workflow_revision);
    }

    /** @param array<string,mixed> $context */
    public function currentDeviation(User $notifiable, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $reader = $this->ownership->eligibleUsers($lab)->find($notifiable->id);
        $severity = $context['severity'] ?? null;
        $supplier = (int) ($context['supplier_id'] ?? 0);
        if (! $reader || ! in_array($severity, ['critical', 'high'], true) || ! InventoryItemSupplier::whereKey($supplier)->exists()) {
            return false;
        }
        $allowed = ($context['procurement'] ?? false)
            ? $severity === 'critical' && $reader->can('view_iorders')
            : $reader->can('view_isuppliers') && $reader->can('edit_isuppliers');

        return $allowed && VAPNonConformity::where('lab_id', $lab)->where('qualification_supplier_id', $supplier)
            ->where('severity', $severity)->awaitingVerification()->get(['id', 'workflow_revision'])
            ->contains(fn (VAPNonConformity $case): bool => $this->deviationEvent($case) === ($context['event'] ?? null));
    }

    public function notifyReview(InventorySupplierAssessment $assessment, User $sender, Collection $reviewers): void
    {
        $this->sendNotification(
            $assessment,
            $assessment->phase === 'pending' ? 'Avaliação submetida. Confirme o âmbito, as evidências e a proposta.' : 'Verifique a eficácia das medidas tomadas.',
            $sender, $reviewers, 'supplier-review:'.$assessment->id.':'.$assessment->revision(), 'review',
        );
    }

    public function notifyFollowUp(InventorySupplierAssessment $assessment): void
    {
        $this->sendNotification(
            $assessment, 'Confirme as medidas e a sua eficácia até '.$assessment->follow_up_due_at->format('d/m/Y').'.',
            null, $this->usersWithPermission('view_isuppliers', $assessment->lab_id),
            'supplier-follow-up:'.$assessment->id.':'.today()->toDateString(), 'action',
        );
    }

    public function notifyOutcome(InventorySupplierAssessment $assessment, User $sender, string $operation): void
    {
        if ($operation === 'hold' || ($operation === 'decide' && ($assessment->status !== 'approved' || in_array($assessment->risk_level, ['high', 'critical'], true)))) {
            $this->notifySensitiveAssessment($assessment, $sender);

            return;
        }
        $detail = match ($operation) {
            'return' => 'Avaliação devolvida. Consulte o motivo, corrija e volte a submeter.',
            'revise' => 'Medidas devolvidas. Consulte o motivo e reveja a execução.',
            'verify' => 'A eficácia das medidas foi confirmada.',
            'decide' => 'Qualificação aprovada. Consulte o âmbito e os prazos em vigor.',
        };
        $recipients = $this->usersWithPermission('view_isuppliers', $assessment->lab_id)
            ->whereIn('id', [$assessment->owner_id, $assessment->assessed_by_user_id, $assessment->followed_by_id]);

        $this->sendNotification($assessment, $detail, $sender, $recipients,
            'supplier-outcome:'.$assessment->id.':'.$assessment->revision(), $operation === 'decide' ? 'current' : 'feedback');
    }

    public function notifySensitiveAssessment(InventorySupplierAssessment $assessment, User $sender): void
    {
        if (! $assessment->held_at && ! in_array($assessment->status, ['conditional', 'suspended', 'rejected'], true)
            && ! in_array($assessment->risk_level, ['high', 'critical'], true)) {
            return;
        }

        $this->sendNotification(
            $assessment,
            $assessment->held_at ? 'Qualificação suspensa até nova decisão.' : ($assessment->phase === 'draft' ? 'Risco assinalado em preparação. Sem decisão formal.' : 'Monitorização reforçada.'),
            $sender,
            $assessment->phase === 'draft' ? $this->usersWithPermission('view_isuppliers', $assessment->lab_id) : $this->stakeholders($assessment->lab_id),
            'supplier-assessment-sensitive:'.$assessment->id.':'.$assessment->revision(), $assessment->phase === 'draft' ? 'draft' : 'current',
        );
    }

    public function notifyDueSoon(InventorySupplierAssessment $assessment): void
    {
        $this->sendNotification(
            $assessment,
            'Revisão prevista para '.($assessment->next_review_at?->format('d/m/Y') ?? 'data em aberto').'.',
            null,
            $this->stakeholders($assessment->lab_id),
            'supplier-assessment-due-soon:'.$assessment->id.':'.now()->format('Ymd')
        );
    }

    public function notifyOverdue(InventorySupplierAssessment $assessment): void
    {
        $this->sendNotification(
            $assessment,
            'O prazo de revisão foi ultrapassado e requer acção imediata.',
            null,
            $this->stakeholders($assessment->lab_id),
            'supplier-assessment-overdue:'.$assessment->id.':'.now()->format('Ymd')
        );
    }

    public function notifyCriticalRisk(InventorySupplierAssessment $assessment): void
    {
        $this->sendNotification(
            $assessment,
            'Rever antes de novas aquisições.',
            null,
            $this->stakeholders($assessment->lab_id),
            'supplier-assessment-critical:'.$assessment->id.':'.now()->format('Ymd')
        );
    }

    /** @param array<string,mixed> $context */
    public function current(User $notifiable, array $context): bool
    {
        $lab = (int) ($context['lab_id'] ?? 0);
        $reader = $this->ownership->eligibleUsers($lab)->find($notifiable->id);
        $assessment = InventorySupplierAssessment::where('lab_id', $lab)->whereHas('supplier')->find($context['assessment_id'] ?? null);
        if (! $reader || ! $assessment || $assessment->revision() !== ($context['revision'] ?? null)) {
            return false;
        }
        if ($context['procurement'] ?? false) {
            if (($context['purpose'] ?? null) !== 'current' || ! $reader->can('view_iorders')) {
                return false;
            }
        } elseif (! $reader->can('view_isuppliers')) {
            return false;
        }

        return match ($context['purpose'] ?? null) {
            'review' => $reader->can('edit_isuppliers') && ($assessment->phase === 'pending' || $assessment->action_state === 'verification'),
            'feedback' => in_array($reader->id, [$assessment->owner_id, $assessment->assessed_by_user_id, $assessment->followed_by_id], true),
            'draft' => $assessment->phase === 'draft',
            'action' => in_array($assessment->action_state, ['open', 'verification'], true),
            'current' => InventorySupplierAssessment::current($lab)->whereKey($assessment->id)->exists(),
            default => false,
        };
    }

    private function stakeholders(int $labId): Collection
    {
        return $this->usersWithPermission(['view_isuppliers', 'view_iorders'], $labId);
    }

    /** @param string|list<string> $permission */
    private function usersWithPermission(string|array $permission, int $labId): Collection
    {
        return $this->ownership->eligibleUsers($labId)->with(['roles.permissions', 'permissions'])->get()
            ->filter(fn (User $reader): bool => $reader->canAny((array) $permission));
    }

    private function sendNotification(
        InventorySupplierAssessment $assessment,
        string $detail,
        ?User $sender,
        Collection $recipients,
        string $cacheKey,
        string $purpose = 'current',
    ): void {
        $targets = $recipients
            ->filter()
            ->reject(fn ($recipient) => $recipient instanceof User && $recipient->is($sender))
            ->unique(fn ($recipient) => get_class($recipient).':'.$recipient->getKey())
            ->values();

        if ($targets->isEmpty()) {
            return;
        }

        if ($assessment->wasRecentlyCreated) {
            $assessment = $assessment->fresh() ?? $assessment;
        }
        $context = [
            'assessment_id' => $assessment->id,
            'revision' => $assessment->revision(),
            'purpose' => $purpose,
            'lab_id' => $assessment->lab_id,
            'actor_name' => $sender?->name ?? 'Sistema',
            'supplier_name' => $assessment->supplier?->name ?? ('Fornecedor #'.$assessment->inventory_item_supplier_id),
            'status' => $assessment->held_at ? 'Suspenso' : (InventorySupplierAssessment::PHASES[$assessment->phase] ?? 'Em preparação'),
            'risk_level' => InventorySupplierAssessment::RISKS[$assessment->risk_level] ?? $assessment->risk_level,
            'detail' => $detail,
            'document_url' => route('supplier-assessments.show', ['supplier' => $assessment->inventory_item_supplier_id, 'assessment' => $assessment->id]),
        ];
        if (! $assessment->held_at && in_array($assessment->phase, ['legacy', 'decided'], true)) {
            $context['status'] = InventorySupplierAssessment::DECISIONS[$assessment->status] ?? $assessment->status;
        }
        $supplierId = $assessment->inventory_item_supplier_id;
        $cacheKey = 'supplier-assessment-notification:lab:'.$assessment->lab_id.':'.$cacheKey;
        DB::afterCommit(function () use ($targets, $context, $cacheKey, $supplierId): void {
            if (! Cache::add($cacheKey, true, now()->addHours(12))) {
                return;
            }

            try {
                [$readers, $buyers] = $targets->partition(fn (User $reader): bool => $reader->can('view_isuppliers'));
                $sent = $readers->isEmpty() ? 0 : $this->templates->notify($readers, 'inventory.supplier_assessment', $context);
                if ($buyers->isNotEmpty() && $context['purpose'] === 'current') {
                    $sent += $this->templates->notify($buyers, 'inventory.supplier_assessment', [
                        ...$context, 'procurement' => true,
                        'document_url' => route('vap-inventory.orders.index', ['supplier_id' => $supplierId]),
                    ]);
                }
                if (! $sent) {
                    Cache::forget($cacheKey);
                }
            } catch (Throwable $exception) {
                Cache::forget($cacheKey);
                report($exception);
            }
        });
    }
}
