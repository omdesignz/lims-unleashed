<?php

namespace App\Services;

use App\Models\AuditCheck;
use App\Models\Complaint;
use App\Models\InternalAudit;
use App\Models\QualityImprovement;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\Rating;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ImprovementSources
{
    public const TYPES = [
        'rating' => 'Avaliação do cliente', 'audit_check' => 'Constatação de auditoria',
        'quality_objective' => 'Período de um objectivo', 'complaint' => 'Reclamação', 'risk' => 'Oportunidade registada',
    ];

    public function __construct(private readonly ReviewDecisionSources $records, private readonly ObjectiveRegister $objectives) {}

    /** @return array<string,string> */
    public static function available(User $reader): array
    {
        return array_filter(self::TYPES, fn (string $type): bool => ReviewDecisionSources::allowed($reader, ReviewDecisionSources::TOPICS[$type]), ARRAY_FILTER_USE_KEY);
    }

    /** The plan, evidence and output may refer to confidential sources. They share the same access boundary. */
    public static function visible(User $reader, int $lab): Builder
    {
        $items = QualityImprovement::query()->where('lab_id', $lab);
        if (! $reader->canAny(QualityImprovement::READ)) {
            return $items->whereRaw('false');
        }
        $allowed = array_keys(self::available($reader));

        foreach (array_diff(array_keys(self::TYPES), $allowed) as $type) {
            $items->where(fn (Builder $query) => $query->whereNull('events')->orWhereJsonDoesntContain('events', [['source_type' => $type]]));
        }

        return $items->whereNotExists(fn (Query $q) => $q->from('quality_improvement_links')
            ->whereColumn('improvement_id', 'quality_improvements.id')->whereNotIn('source_type', $allowed));
    }

    public static function linked(int $lab, string $type, int $id): bool
    {
        return DB::table('quality_improvement_links')->where('lab_id', $lab)->where('source_type', $type)->where('source_id', $id)->exists();
    }

    /** The first date at which a whole reporting period after implementation has elapsed. */
    public static function firstReading(string $frequency, string $after): string
    {
        $months = QualityObjective::FREQUENCIES[$frequency];
        $date = CarbonImmutable::parse($after);

        return $date->startOfMonth()->addMonths(2 * $months - (($date->month - 1) % $months))->toDateString();
    }

    public static function stamp(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private static function key(string $type, int $id, ?string $period = null): string
    {
        return $type.':'.$id.($period ? ':'.$period : '');
    }

    /** @param array<array-key,array<string,mixed>> $records
     * @return Collection<array-key,array<string,mixed>>
     */
    private function sourceCards(int $lab, array $records): Collection
    {
        $items = collect($records);
        $ratings = $items->where('type', 'rating')->pluck('id');
        $responses = $ratings->isEmpty() ? collect() : Rating::query()->customers($lab)->whereKey($ratings->all())
            ->get(['id', 'criteria', 'metadata', 'reply_requested', 'created_at'])->keyBy('id');

        return $items->map(function (array $row) use ($responses): array {
            $card = [
                ...Arr::only($row, ['id', 'type', 'title', 'reference', 'url', 'state', 'ready']),
                'period_start' => null, 'stamp' => self::stamp($row),
                'proof' => self::stamp([$row['ready'], $row['revision']]),
            ];
            $response = $row['type'] === 'rating' ? $responses->get($row['id']) : null;
            if ($response) {
                $criteria = collect($response->breakdown())->where('score', '<=', 2)->sortBy('score')->take(3)
                    ->map(fn (array $criterion): string => Str::limit($criterion['name'], 65).' '.$criterion['score'].'/5');
                $card['detail'] = implode(' · ', array_filter([$response->created_at?->format('d/m/Y'), $criteria->implode(' · '),
                    $response->reply_requested ? 'Resposta solicitada' : null]));
            }

            return $card;
        });
    }

    /**
     * Resolve labels and destinations in batches. The original period key also works for
     * automatic results that have no row in quality_objective_measurements.
     *
     * @param  array<string,list<int>>  $ids
     * @return Collection<string,array<string,mixed>>
     */
    private function resolve(User $reader, int $lab, array $ids): Collection
    {
        $ids = array_intersect_key($ids, self::available($reader));
        $periods = $ids['quality_objective'] ?? [];
        unset($ids['quality_objective']);
        if (! empty($ids['risk'])) {
            $ids['risk'] = QualityRisk::query()->where('lab_id', $lab)->where('kind', 'opportunity')->whereKey($ids['risk'])->pluck('id')->all();
        }
        $items = $this->sourceCards($lab, $this->records->load($reader, $lab, $ids));
        if (! $periods) {
            return $items;
        }
        foreach ($this->objectives->rows($reader, $lab, $periods) as $objective) {
            $firstReading = self::firstReading($objective['frequency'], today()->toDateString());
            $hasWindow = ! $objective['ends_on'] || $objective['ends_on'] >= CarbonImmutable::parse($firstReading)->subDay()->toDateString();
            foreach ($objective['track'] as $point) {
                $period = $point['start'];
                $metric = [
                    ...Arr::only($objective, ['unit', 'direction', 'target', 'source', 'frequency']),
                    ...Arr::only($point, ['from', 'end', 'closed', 'value', 'detail', 'met', 'drift', 'correction_revision']),
                ];
                $unit = $objective['unit'] ? ' '.$objective['unit'] : '';
                $result = $point['value'] === null ? 'Sem medição' : str_replace('.', ',', (string) $point['value']).$unit;
                $target = ($objective['direction'] === 'at_least' ? '≥ ' : '≤ ').str_replace('.', ',', (string) $objective['target']).$unit;
                $items[self::key('quality_objective', $objective['id'], $period)] = [
                    'type' => 'quality_objective', 'id' => $objective['id'], 'period_start' => $period, 'metric' => $metric,
                    'active' => $objective['status'] === 'active', 'can_measure' => $hasWindow && $objective['status'] === 'active', 'ends_on' => $objective['ends_on'],
                    'title' => $objective['title'], 'reference' => $objective['reference'].' · '.($objective['frequency'] === 'monthly'
                        ? CarbonImmutable::parse($period)->format('m/Y')
                        : CarbonImmutable::parse($point['from'])->format('d/m/Y').' a '.CarbonImmutable::parse($point['end'])->format('d/m/Y')),
                    'state' => $result.' · meta '.$target.' · '.$point['label'],
                    'url' => route('quality-objectives.show', [$objective['id'], 'period' => $period]),
                    'ready' => $point['closed'] && $point['value'] !== null && ! $point['drift'],
                    'stamp' => self::stamp([$metric, $objective['title'], $point['period_revision'], $objective['status'], $objective['ends_on']]),
                    'proof' => self::stamp([$metric, $period, $objective['id']]),
                ];
            }
        }

        return $items;
    }

    /** @return array<string,mixed>|null */
    public function source(User $reader, int $lab, string $type, int $id, ?string $period): ?array
    {
        return $this->resolve($reader, $lab, [$type => [$id]])->get(self::key($type, $id, $period));
    }

    /** @return list<array<string,mixed>> */
    public function search(User $reader, int $lab, string $type, ?string $query): array
    {
        abort_unless(isset(self::available($reader)[$type]), 403);
        $query = trim((string) $query);
        $pattern = '%'.addcslashes($query, '%_\\').'%';
        if ($type === 'rating') {
            $records = Rating::query()->customers($lab);
            if (preg_match('/^SAT-(\d{0,15})$/i', $query, $number)) {
                $records->where(fn (Builder $builder) => $builder->whereKey((int) $number[1])
                    ->orWhereRaw("lpad(id::text, greatest(6, length(id::text)), '0') like ?", [$number[1].'%']));
            } elseif ($query !== '') {
                $records->where(function (Builder $builder) use ($pattern, $query): void {
                    $builder->whereLike('review', $pattern)
                        ->orWhereRaw("exists (select 1 from jsonb_array_elements(
                            case when jsonb_typeof(metadata::jsonb->'criteria_snapshot') = 'array'
                            then metadata::jsonb->'criteria_snapshot' else '[]'::jsonb end
                        ) as part where part->>'name' ilike ?)", [$pattern]);
                    if (preg_match('/^#?(\d{1,15})$/', $query, $number)) {
                        $builder->orWhereKey((int) $number[1]);
                    }
                });
            }
            $ids = $records->latest('id')->limit(25)->pluck('id')->all();

            return $this->resolve($reader, $lab, ['rating' => $ids])->sortByDesc('id')->values()->all();
        }
        if (! in_array($type, ['quality_objective', 'risk'], true)) {
            $rows = $this->records->search($reader, $lab, ReviewDecisionSources::TOPICS[$type], $type === 'audit_check' && strtoupper($query) === 'AI-' ? null : $query);

            return $this->sourceCards($lab, $rows)->values()->all();
        }
        $id = preg_match('/^(?:OP-|OQ-|#)?0*(\d{1,15})$/i', $query, $matches) ? (int) $matches[1] : 0;
        $records = $type === 'risk' ? QualityRisk::query()->where('kind', 'opportunity') : QualityObjective::query();
        $ids = $records->where('lab_id', $lab)->where(function (Builder $builder) use ($id, $pattern, $query, $type): void {
            $builder->whereKey($id)->orWhereLike('title', $pattern);
            if (preg_match($type === 'risk' ? '/^OP-(\d{0,15})$/i' : '/^OQ-(\d{0,15})$/i', $query, $number)) {
                $builder->orWhereRaw("lpad(id::text, greatest(4, length(id::text)), '0') like ?", [$number[1].'%']);
            }
        })
            ->latest('id')->limit(25)->pluck('id')->all();

        return $this->resolve($reader, $lab, [$type => $ids])->sortByDesc('period_start')->values()->all();
    }

    /** @return list<array<string,mixed>> */
    public function suggestions(User $reader, int $lab): array
    {
        $allowed = self::available($reader);
        $seen = DB::table('quality_improvement_links')->where('lab_id', $lab)->whereIn('source_type', array_keys($allowed))
            ->get(['source_type', 'source_id', 'period_start'])->keyBy(fn (object $row): string => self::key($row->source_type, $row->source_id, $row->period_start));
        $queries = [
            'rating' => Rating::query()->customers($lab)
                ->where(fn (Builder $q) => $q->where('lowest_score', '<=', 2)->orWhere('reply_requested', true)->orWhereNotNull('review'))
                ->orderBy('lowest_score'),
            'audit_check' => AuditCheck::query()->where('lab_id', $lab)->whereIn('verdict', ['opportunity', 'observation'])
                ->whereHas('audit', fn (Builder $q) => $q->where('lab_id', $lab)->where('status', '!=', InternalAudit::CANCELLED)),
            'complaint' => Complaint::query()->where('lab_id', $lab)->whereIn('outcome', ['upheld', 'partly']),
            'risk' => QualityRisk::query()->where('lab_id', $lab)->where('kind', 'opportunity')->where('status', 'open')->whereNull('outcome'),
        ];
        $ids = [];
        foreach (array_intersect_key($queries, $allowed) as $type => $query) {
            $ids[$type] = $query->whereIntegerNotInRaw('id', $seen->where('source_type', $type)->pluck('source_id')->all())
                ->latest('id')->limit(6)->pluck('id')->all();
        }
        if (isset($allowed['quality_objective'])) {
            $ids['quality_objective'] = QualityObjective::query()->where('lab_id', $lab)->where('status', 'active')->pluck('id')->all();
        }
        $rows = $this->resolve($reader, $lab, $ids);

        return $rows->reject(fn (array $row, string $key): bool => $seen->has($key)
            || ($row['type'] === 'quality_objective' && (! $row['ready'] || $row['metric']['met'] !== false)))
            ->sortByDesc('period_start')->groupBy('type')->flatMap(fn (Collection $rows): Collection => $rows->take(6))->values()->all();
    }

    /**
     * @param  Collection<int,QualityImprovement>  $items
     * @return array<int,array<string,mixed>>
     */
    public function context(User $reader, int $lab, Collection $items, bool $detail = false): array
    {
        $links = DB::table('quality_improvement_links')->where('lab_id', $lab)
            ->whereIn('improvement_id', $items->pluck('id'))->orderBy('id')->get();
        $ids = $links->groupBy('source_type')->map(fn (Collection $rows): array => $rows->pluck('source_id')->unique()->values()->all());
        $entries = $this->resolve($reader, $lab, $ids->all());
        $grouped = $links->groupBy('improvement_id');
        $contexts = [];
        $pendingDocuments = DocumentQualityLinks::pending($lab, 'improvement', $items->pluck('id')->all());
        foreach ($items as $item) {
            $required = $item->requiredLinks();
            $baselines = collect($item->events)->whereNotNull('metric_link_id')->pluck('cycle', 'metric_link_id');
            $results = collect($item->events)->whereNotNull('confirmation_link_id')->pluck('cycle', 'confirmation_link_id');
            $origins = $grouped->get($item->id, collect())->map(function (object $link) use ($entries, $required, $baselines, $results): array {
                $source = $entries->get(self::key($link->source_type, $link->source_id, $link->period_start));

                return [
                    'baseline_cycle' => $baselines->get($link->id), 'confirmation_cycle' => $results->get($link->id),
                    'link_id' => $link->id, 'required' => in_array($link->id, $required, true), 'missing' => ! $source,
                    ...($source ?? ['type' => $link->source_type, 'id' => $link->source_id, 'period_start' => $link->period_start,
                        'reference' => 'Origem indisponível', 'state' => 'Reveja a ligação', 'ready' => false, 'proof' => null, 'stamp' => null]),
                ];
            });
            $checks = $origins->where('required', true);
            $baseline = $item->objective_id ? $entries->get(self::key('quality_objective', $item->objective_id, $item->baseline_start->toDateString())) : null;
            $changed = $item->objective_id && (! ($baseline['ready'] ?? false) || $baseline['proof'] !== $item->baseline_revision);
            $blocked = in_array($item->id, $pendingDocuments, true) || $changed || $checks->count() !== count($required) || $checks->contains('ready', false);
            $proof = self::stamp([$checks->pluck('proof', 'link_id')->all(), $baseline['proof'] ?? null]);
            $confirmation = $item->confirmation_start ? $entries->get(self::key('quality_objective', $item->objective_id, $item->confirmation_start->toDateString())) : null;
            $stale = $item->status === 'effective' && ($blocked || $item->checked_revision !== self::confirmation($proof, $confirmation));
            $readOn = $baseline && $item->implemented_at
                ? self::firstReading($baseline['metric']['frequency'], $item->implemented_at->toDateString()) : null;
            $options = $detail && $readOn
                ? $entries->where('type', 'quality_objective')->where('id', $item->objective_id)->filter(fn (array $entry): bool => $entry['ready']
                    && $entry['period_start'] > $baseline['period_start'] && $entry['metric']['from'] > $item->implemented_at->toDateString()
                    && $entry['metric']['end'] === CarbonImmutable::parse($entry['period_start'])->addMonths(QualityObjective::FREQUENCIES[$entry['metric']['frequency']])->subDay()->toDateString())
                    ->sortByDesc('period_start')->values()->all()
                : [];

            $contexts[$item->id] = [
                'links' => $origins->values()->all(), 'blocked' => $blocked, 'outdated' => $stale, 'baseline_changed' => $changed,
                'evidence_stamp' => self::stamp($origins->pluck('stamp', 'link_id')->all()),
                'proof' => $proof, 'read_on' => $readOn, 'confirmations' => $options, 'confirmation' => $confirmation, 'baseline_period' => $baseline,
            ];
        }

        return $contexts;
    }

    /** @param array<string,mixed>|null $confirmation */
    public static function confirmation(string $proof, ?array $confirmation): string
    {
        return self::stamp([$proof, $confirmation['proof'] ?? null]);
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function attach(User $actor, QualityImprovement $item, array $data, bool $creating = false): array
    {
        $type = $data['source_type'];
        abort_unless(isset(self::available($actor)[$type]), 403);
        $id = (int) $data['source_id'];
        $period = $data['period_start'] ?? null;
        $class = match ($type) {
            'rating' => Rating::class, 'audit_check' => AuditCheck::class, 'quality_objective' => QualityObjective::class,
            'complaint' => Complaint::class, 'risk' => QualityRisk::class,
        };
        $class::query()->where('lab_id', $item->lab_id)->whereKey($id)->lockForUpdate()->firstOrFail();
        $source = $this->source($actor, $item->lab_id, $type, $id, $period);
        if (! $source || ! hash_equals($source['stamp'], $data['source_stamp'])) {
            throw ValidationException::withMessages(['source_stamp' => 'A origem mudou ou já não está disponível. Volte a escolhê-la.']);
        }
        $identity = ['lab_id' => $item->lab_id, 'source_type' => $type, 'source_id' => $id, 'period_start' => $period];
        $links = DB::table('quality_improvement_links')->where($identity);
        if ($creating && $links->clone()->whereIn('improvement_id', QualityImprovement::query()->where('lab_id', $item->lab_id)
            ->whereNotIn('status', ['effective', 'dismissed'])->select('id'))->exists()) {
            throw ValidationException::withMessages(['source_stamp' => 'Já existe uma melhoria em curso para esta origem. Consulte a melhoria associada.']);
        }
        if ($links->where('improvement_id', $item->id)->exists()) {
            throw ValidationException::withMessages(['source_stamp' => 'Esta origem já faz parte da melhoria.']);
        }
        $key = DB::table('quality_improvement_links')->insertGetId([
            ...$identity, 'improvement_id' => $item->id, 'created_by_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['link_id' => $key, 'reference' => $source['reference'], ...Arr::except($identity, 'lab_id')];
    }
}
