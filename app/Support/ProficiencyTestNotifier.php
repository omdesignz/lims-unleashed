<?php

namespace App\Support;

use App\Models\Permission;
use App\Models\ProficiencyTest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProficiencyTestNotifier
{
    public function __construct(private readonly NotificationTemplateService $templates) {}

    public function notifyCreated(ProficiencyTest $test): void
    {
        $this->send(
            $test,
            sprintf('Planeado com o provedor %s.', $test->provider_name),
            'created:'.$test->id
        );
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function notifyUpdated(ProficiencyTest $test, array $before): void
    {
        $statusChanged = ($before['status'] ?? null) !== $test->status;
        $outcomeChanged = ($before['outcome'] ?? null) !== $test->outcome;
        $becameUnsatisfactory = ($before['outcome'] ?? null) !== 'unsatisfactory' && $test->outcome === 'unsatisfactory';

        if (! $statusChanged && ! $outcomeChanged) {
            return;
        }

        $message = $becameUnsatisfactory
            ? 'O resultado foi insatisfatório e exige análise de causa e acção correctiva.'
            : 'Consulte a ronda para ver o que mudou.';

        $this->send(
            $test,
            $message,
            'updated:'.$test->id.':'.$test->updated_at?->format('YmdHi')
        );
    }

    public function notifyDueSoon(ProficiencyTest $test): void
    {
        $this->send(
            $test,
            sprintf('Prazo: %s.', $test->deadlineDate()?->format('d/m/Y') ?? 'data em aberto'),
            'due-soon:'.$test->id.':'.now()->format('Ymd'),
            now()->addHours(18)
        );
    }

    public function notifyOverdue(ProficiencyTest $test): void
    {
        $this->send(
            $test,
            'O prazo foi ultrapassado e requer acção imediata.',
            'overdue:'.$test->id.':'.now()->format('Ymd'),
            now()->addHours(18)
        );
    }

    public function notifyResultsUpdated(ProficiencyTest $test): void
    {
        $summary = $test->performance_summary ?? $test->calculatePerformanceSummary();
        $hasCriticalResult = (int) ($summary['unsatisfactory'] ?? 0) > 0;

        $this->send(
            $test,
            $hasCriticalResult
                ? 'Há resultados insatisfatórios que exigem uma acção correctiva documentada.'
                : 'Recebeu novos resultados e está pronto para revisão técnica.',
            'results-updated:'.$test->id.':'.$test->updated_at?->format('YmdHi')
        );
    }

    private function recipients(int $labId): Collection
    {
        return $this->labUsers($labId)
            ->role('admin')
            ->get()
            ->concat($this->usersWithPermission('view_proficiency_tests', $labId))
            ->concat($this->usersWithPermission('view_analysis', $labId))
            ->unique('id')
            ->values();
    }

    private function usersWithPermission(string $permission, int $labId): Collection
    {
        if (! Permission::query()->where('name', $permission)->exists()) {
            return collect();
        }

        return $this->labUsers($labId)
            ->permission($permission)
            ->get();
    }

    /** @return Builder<User> */
    private function labUsers(int $labId): Builder
    {
        return User::query()
            ->whereIn('users.id', DB::table('lab_user')->where('lab_id', $labId)->select('user_id'))
            ->where('is_active', true)
            ->whereNotNull('email_verified_at');
    }

    private function send(
        ProficiencyTest $test,
        string $detail,
        string $cacheKey,
        mixed $ttl = null,
    ): void {
        if (! $test->lab_id) {
            return;
        }

        $targets = $this->recipients((int) $test->lab_id);

        if ($targets->isEmpty()) {
            return;
        }

        if (! Cache::add('proficiency-test-notification:'.$test->lab_id.':'.$cacheKey, true, $ttl ?? now()->addHours(6))) {
            return;
        }

        $this->templates->notify($targets, 'quality.proficiency_test.updated', [
            'lab_id' => (int) $test->lab_id,
            'document_number' => $test->round_reference,
            'status' => ProficiencyTest::STAGES[$test->status] ?? $test->status,
            'outcome' => mb_strtolower(ProficiencyTest::OUTCOMES[$test->outcome ?: 'pending'] ?? $test->outcome),
            'detail' => $detail,
            'document_url' => route('proficiency_tests.show', $test),
        ]);
    }
}
