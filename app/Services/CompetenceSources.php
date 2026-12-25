<?php

namespace App\Services;

use App\Models\CompetencePlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CompetenceSources
{
    public const TYPES = ['audit_check' => 'Constatação de auditoria', 'non_conformity' => 'Não conformidade'];

    public function __construct(private readonly QualityRecordLookup $lookup) {}

    /** @param list<int> $ids */
    private static function links(int $lab, string $type, array $ids): Builder
    {
        return DB::table('competence_sources')->where('lab_id', $lab)->where('source_type', $type)->whereIn('source_id', $ids);
    }

    /** @param list<int> $ids
     * @return list<int>
     */
    public static function linkedIds(int $lab, string $type, array $ids): array
    {
        return self::links($lab, $type, $ids)->distinct()->pluck('source_id')->all();
    }

    public static function pending(int $lab, string $type, int $id): bool
    {
        return self::links($lab, $type, [$id])->whereNull('fulfilled_at')->whereNull('withdrawn_at')->exists();
    }

    public static function ensureAnswered(int $lab, string $type, int $id, string $field): void
    {
        if (self::pending($lab, $type, $id)) {
            throw ValidationException::withMessages([$field => 'Há formação por concluir. Registe a autorização ou justifique a retirada do pedido.']);
        }
    }

    /** @return array<string,string> */
    public function types(User $user): array
    {
        return array_filter(self::TYPES, fn (string $type): bool => $this->lookup->canEdit($user, $type), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string,mixed> */
    public function origin(User $user, int $lab, string $type, int $id, bool $lock = false): array
    {
        abort_unless(isset(self::TYPES[$type]) && $this->lookup->canEdit($user, $type), 403);
        $source = $this->lookup->sources($user, $lab, $type)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        $row = $this->lookup->source($type, $source);
        if (! $row['open']) {
            throw ValidationException::withMessages(['source_id' => 'O seguimento desta origem já terminou.']);
        }

        return $row;
    }

    /** @param array<string,mixed> $values */
    public function attach(CompetencePlan $plan, User $actor, array $values): int
    {
        $type = $values['source_type'];
        $id = (int) $values['source_id'];
        $row = $this->origin($actor, $plan->lab_id, $type, $id, true);
        if (! hash_equals($row['revision'], $values['source_revision'])) {
            throw ValidationException::withMessages(['source_id' => 'A origem mudou. Confirme a versão actual.']);
        }
        if (self::links($plan->lab_id, $type, [$id])->where('plan_id', $plan->id)->whereNull('withdrawn_at')->exists()) {
            throw ValidationException::withMessages(['source_id' => 'Este plano já está associado ao registo.']);
        }
        $authorized = $plan->status === 'authorized' && in_array($plan->qualification?->monitoringStatus(), ['active', 'expiring_soon', 'expiring_critical'], true);
        if (! in_array($plan->status, CompetencePlan::OPEN, true) && ! $authorized) {
            throw ValidationException::withMessages(['source_id' => 'Seleccione um plano em curso ou uma autorização válida.']);
        }

        return DB::table('competence_sources')->insertGetId([
            'plan_id' => $plan->id, 'lab_id' => $plan->lab_id, 'source_type' => $type, 'source_id' => $id,
            'created_by_id' => $actor->id, 'reason' => $values['reason'] ?? $plan->need,
            'fulfilled_at' => $authorized ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function withdraw(CompetencePlan $plan, User $actor, int $id, string $reason): void
    {
        $link = DB::table('competence_sources')->where('lab_id', $plan->lab_id)->where('plan_id', $plan->id)
            ->whereNull('withdrawn_at')->whereNull('fulfilled_at')->lockForUpdate()->find($id);
        if (! $link) {
            throw ValidationException::withMessages(['link_id' => 'Este pedido já não está pendente.']);
        }
        $this->origin($actor, $plan->lab_id, $link->source_type, $link->source_id, true);
        DB::table('competence_sources')->where('id', $id)->update([
            'withdrawn_by_id' => $actor->id, 'withdrawal_reason' => $reason, 'withdrawn_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function resolve(CompetencePlan $plan, User $actor, ?string $cancellation = null): void
    {
        $pending = DB::table('competence_sources')->where('lab_id', $plan->lab_id)->where('plan_id', $plan->id)
            ->whereNull('withdrawn_at')->whereNull('fulfilled_at');
        if ($cancellation !== null) {
            foreach ($pending->orderBy('id')->pluck('id') as $id) {
                $this->withdraw($plan, $actor, $id, $cancellation);
            }

            return;
        }
        $pending->update(['fulfilled_at' => now(), 'updated_at' => now()]);
    }

    /** @return Collection<int,array<string,mixed>> */
    public function forPlan(CompetencePlan $plan, User $actor): Collection
    {
        $links = DB::table('competence_sources')->where('lab_id', $plan->lab_id)->where('plan_id', $plan->id)->latest('id')->get();

        return $links->groupBy('source_type')->flatMap(function (Collection $rows, string $type) use ($plan, $actor): Collection {
            $records = $this->lookup->sources($actor, $plan->lab_id, $type)->whereKey($rows->pluck('source_id')->all())->get()->keyBy('id');

            return $rows->map(function (object $row) use ($records, $type, $actor): ?array {
                $record = $records->get($row->source_id);
                if (! $record) {
                    return null;
                }
                $source = $this->lookup->source($type, $record);

                return ['id' => $row->id, 'source' => $source, 'reason' => $row->reason, 'withdrawal' => $row->withdrawal_reason,
                    'fulfilled_at' => $row->fulfilled_at, 'can_withdraw' => $source['open'] && ! $row->fulfilled_at && ! $row->withdrawn_at
                        && CompetencePlan::manages($actor) && $this->lookup->canEdit($actor, $type)];
            })->filter();
        })->values();
    }

    /** @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public function panels(User $user, int $lab, string $type, array $ids): array
    {
        $canCreate = CompetencePlan::manages($user) && $this->lookup->canEdit($user, $type);
        $records = $this->lookup->sources($user, $lab, $type)->whereKey($ids)->get();
        $links = self::links($lab, $type, $records->modelKeys())->latest('id')->get();
        $plans = CompetencePlan::query()->visibleTo($user, $lab)->whereKey($links->pluck('plan_id')->all())
            ->with(['trainee:id,name', 'qualification'])->get()->keyBy('id');

        return $records->mapWithKeys(function (Model $record) use ($links, $plans, $canCreate, $type): array {
            $rows = $links->where('source_id', $record->id);
            $open = $canCreate && $this->lookup->source($type, $record)['open'];
            $entries = $rows->map(function (object $row) use ($plans): ?array {
                $plan = $plans->get($row->plan_id);

                return $plan ? [...self::summary($plan), 'withdrawal' => $row->withdrawal_reason, 'fulfilled_at' => $row->fulfilled_at] : null;
            })->filter()->values();

            return [$record->id => [
                'entries' => $entries, 'blocked' => $rows->whereNull('fulfilled_at')->whereNull('withdrawn_at')->isNotEmpty(),
                'new_url' => $open ? route('competence-matrix.index', ['source_type' => $type, 'source_id' => $record->id]) : null,
            ]];
        })->all();
    }

    /** @return array<string,mixed> */
    public static function summary(CompetencePlan $plan): array
    {
        return ['id' => $plan->id, 'reference' => $plan->reference(), 'url' => $plan->url(), 'name' => $plan->trainee?->name,
            'capability' => $plan->label(), 'status' => $plan->status, 'due_on' => $plan->due_on->toDateString(),
            'stage' => $plan->status === 'authorized' && $plan->qualification?->monitoringStatus() === 'expired' ? 'Caducada' : CompetencePlan::STAGES[$plan->status]];
    }
}
