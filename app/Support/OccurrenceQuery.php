<?php

namespace App\Support;

use App\Models\Occurrence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * The occurrences of one laboratory, read by where they are in their treatment. The stage
 * comes from what was recorded, so it can never disagree with the dossier.
 */
class OccurrenceQuery
{
    public const STAGES = ['new', 'treating', 'verify', 'closed'];

    private const CARDS_PER_LANE = 8;

    /** @param  array<string, mixed>  $filters
     * @return Builder<Occurrence>
     */
    public function query(int $labId, array $filters): Builder
    {
        return Occurrence::query()->where('lab_id', $labId)
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(
                fn (Builder $query) => $query->whereLike('issue_description', "%{$search}%")->orWhereLike('occurrence_no', "%{$search}%")
            ))
            ->when(data_get($filters, 'date.start'), fn (Builder $query, string $date) => $query->whereBetween('date_reported', [
                Carbon::parse($date)->startOfDay(),
                Carbon::parse(data_get($filters, 'date.end'))->endOfDay(),
            ]))
            ->when(($filters['filter'] ?? null) === 'trashed', fn (Builder $query) => $query->withTrashed())
            ->when($filters['stage'] ?? null, fn (Builder $query, string $stage) => $stage === 'overdue' ? $this->overdue($query) : $this->inStage($query, $stage));
    }

    /** @return array<string, int> */
    public function stats(int $labId): array
    {
        $count = fn (string $stage): int => $this->inStage(Occurrence::query()->where('lab_id', $labId), $stage)->count();
        $stages = collect(self::STAGES)->mapWithKeys(fn (string $stage): array => [$stage => $count($stage)]);

        return [
            'total' => $stages->sum(),
            ...$stages->all(),
            'overdue' => $this->overdue(Occurrence::query()->where('lab_id', $labId))->count(),
        ];
    }

    /**
     * The open occurrences by stage, the ones running out of time first.
     *
     * @return list<array{key: string, count: int, records: list<array<string, mixed>>}>
     */
    public function board(int $labId): array
    {
        return collect(self::STAGES)->map(function (string $stage) use ($labId): array {
            $query = $this->inStage(Occurrence::query()->where('lab_id', $labId), $stage);

            return [
                'key' => $stage,
                'count' => (clone $query)->count(),
                'records' => $query->with(['category:id,name', 'department:id,name', 'user:id,name'])
                    ->when(
                        $stage === 'closed',
                        fn (Builder $query) => $query->latest('date_closed'),
                        fn (Builder $query) => $query->orderByRaw('implementation_date asc nulls last')->oldest('date_reported'),
                    )->latest('id')->limit(self::CARDS_PER_LANE)->get()
                    ->map(fn (Occurrence $occurrence): array => [
                        'id' => $occurrence->id,
                        'reference' => $occurrence->occurrence_no,
                        'title' => $occurrence->issue_description,
                        'category' => $occurrence->category?->name,
                        'department' => $occurrence->department?->name,
                        'owner' => $occurrence->user?->name ?? $occurrence->responsible_name,
                        'reported_at' => $occurrence->date_reported?->toDateString(),
                        'due_at' => $occurrence->implementation_date?->toDateString(),
                        'closed_at' => $occurrence->date_closed?->toDateString(),
                        'is_overdue' => $occurrence->isOverdue(),
                    ])->all(),
            ];
        })->all();
    }

    /**
     * Who touched the dossier and when it changed stage, newest first.
     *
     * @return list<array{id: int, created: bool, archived: bool|null, from: string|null, stage: string|null, actor: string|null, at: string|null}>
     */
    public function history(Occurrence $occurrence): array
    {
        return Activity::query()->where('subject_type', $occurrence->getMorphClass())->where('subject_id', $occurrence->id)
            ->where('description', 'like', '%ocorrência%')->with('causer:id,name')->latest('id')->limit(50)->get()
            ->map(fn (Activity $entry): array => [
                'id' => $entry->id,
                'created' => str_starts_with((string) $entry->description, 'registou'),
                'archived' => match (true) {
                    str_starts_with((string) $entry->description, 'arquivou') => true,
                    str_starts_with((string) $entry->description, 'restaurou') => false,
                    default => null,
                },
                'from' => $entry->getProperty('from'),
                'stage' => $entry->getProperty('stage'),
                'actor' => $entry->causer?->name,
                'at' => $entry->created_at?->toIso8601String(),
            ])->all();
    }

    /** The same rule as Occurrence::stage(), for the database.
     *
     * @param  Builder<Occurrence>  $query
     * @return Builder<Occurrence>
     */
    private function inStage(Builder $query, string $stage): Builder
    {
        $started = fn (Builder $query) => $query->whereNotNull('implementation_date')
            ->orWhereRaw("coalesce(trim(corrective_action), '') <> ''")->orWhereRaw("coalesce(trim(cause_corrective_actions), '') <> ''");

        return match ($stage) {
            'closed' => $query->whereNotNull('date_closed'),
            'verify' => $query->whereNull('date_closed')->whereNotNull('date_resolved'),
            'treating' => $query->whereNull('date_closed')->whereNull('date_resolved')->where($started),
            default => $query->whereNull('date_closed')->whereNull('date_resolved')->whereNot($started),
        };
    }

    /** @param  Builder<Occurrence>  $query
     * @return Builder<Occurrence>
     */
    private function overdue(Builder $query): Builder
    {
        return $query->whereNull('date_closed')->whereNull('date_resolved')->whereDate('implementation_date', '<', today());
    }
}
