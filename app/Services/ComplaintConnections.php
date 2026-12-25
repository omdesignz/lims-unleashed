<?php

namespace App\Services;

use App\Models\Complaint;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use App\Support\ComplaintQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ComplaintConnections
{
    public const TYPES = ['non_conformity', 'corrective_action'];

    public function __construct(private readonly RiskConnections $connections) {}

    /** @param list<int> $ids
     * @return array<int,list<array<string,mixed>>>
     */
    public function load(User $reader, int $lab, array $ids): array
    {
        if (! $ids || ! $reader->can('view_occurrences')) {
            return [];
        }

        return $this->resolve($lab, $ids, $reader);
    }

    /** Check linked work without giving a satisfaction reader access to complaint details.
     *
     * @param  list<int>  $ids
     * @return array<int,array{ready:bool,revision:string}>
     */
    public function checks(int $lab, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $records = Complaint::query()->where('lab_id', $lab)->whereKey($ids)->get();
        $links = $this->resolve($lab, $records->modelKeys());

        return $records->mapWithKeys(function (Complaint $record) use ($links): array {
            $check = self::check($record, $links[$record->id] ?? []);

            return [$record->id => [
                'ready' => $record->status === 'closed' && ! $check['outdated'],
                'revision' => hash('sha256', $record->revision().$check['revision']),
            ]];
        })->all();
    }

    /** @param list<int> $ids
     * @return array<int,list<array<string,mixed>>>
     */
    private function resolve(int $lab, array $ids, ?User $reader = null): array
    {
        $links = DB::table('complaint_links')->where('lab_id', $lab)->whereIntegerInRaw('complaint_id', $ids)
            ->whereIn('source_type', self::TYPES)->orderBy('source_type')->orderBy('source_id')->get();
        if ($links->isEmpty()) {
            return [];
        }
        $keys = $links->groupBy('source_type')->map(fn (Collection $rows): array => $rows->pluck('source_id')->unique()->values()->all())->all();
        $actions = VAPNonConformityAction::query()->where('lab_id', $lab)->whereIntegerInRaw('nc_id', $keys['non_conformity'] ?? [])
            ->orderBy('id')->get(['id', 'nc_id'])->groupBy('nc_id');
        $keys['corrective_action'] = array_unique([...($keys['corrective_action'] ?? []), ...$actions->flatten(1)->pluck('id')->all()]);
        $resolver = app(ReviewDecisionSources::class);
        $sources = $reader ? $resolver->load($reader, $lab, $keys) : $resolver->objectiveChecks($lab, $keys);

        return $links->groupBy('complaint_id')->map(fn (Collection $rows): array => $rows->map(fn (object $link): array => [
            'type' => $link->source_type, 'id' => $link->source_id,
            ...($sources[$link->source_type.':'.$link->source_id] ?? ['missing' => true, 'ready' => false]),
            'actions' => $link->source_type === 'non_conformity'
                ? $actions->get($link->source_id, collect())->map(fn (VAPNonConformityAction $action): ?array => isset($sources['corrective_action:'.$action->id])
                    ? ['id' => $action->id, ...$sources['corrective_action:'.$action->id]] : null)->filter()->values()->all()
                : [],
        ])->all())->all();
    }

    /** @param list<array<string,mixed>> $links
     * @return array{ready:bool,outdated:bool,revision:string,blocked:int}
     */
    public static function check(Complaint $record, array $links): array
    {
        $blocked = collect($links)->reject(fn (array $source): bool => $source['ready'] ?? false)->count();
        $revision = hash('sha256', json_encode(array_map(fn (array $source): array => [
            $source['type'], $source['id'], $source['revision'] ?? null, $source['ready'] ?? false,
            array_column($source['actions'] ?? [], 'revision', 'id'),
        ], $links), JSON_THROW_ON_ERROR));
        $outdated = $record->status === 'closed' && ($blocked || (($links || $record->checked_sources) && $record->checked_sources !== $revision));

        return ['ready' => ! $blocked, 'outdated' => $outdated, 'revision' => $revision, 'blocked' => $blocked];
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function change(User $actor, Complaint $record, array $data): array
    {
        $type = $data['source_type'];
        $id = (int) $data['source_id'];
        $key = ['lab_id' => $record->lab_id, 'complaint_id' => $record->id, 'source_type' => $type, 'source_id' => $id];
        $found = DB::table('complaint_links')->where($key);
        $source = $this->connections->source($actor, $record->lab_id, $type, $id);
        if ($data['operation'] === 'unlink') {
            if (! $found->delete()) {
                throw ValidationException::withMessages(['source_id' => 'A ligação já não existe.']);
            }
        } else {
            if (! $source || $source['stamp'] !== $data['source_stamp']) {
                throw ValidationException::withMessages(['source_id' => 'O registo mudou ou já não está disponível. Volte a escolhê-lo.']);
            }
            if ($found->exists()) {
                throw ValidationException::withMessages(['source_id' => 'Este registo já está associado à reclamação.']);
            }
            DB::table('complaint_links')->insert($key);
        }

        return ['source_type' => $type, 'source_id' => $id, 'source_reference' => $source['reference'] ?? null];
    }

    /** Called inside the non-conformity creation transaction, under the laboratory lock. */
    public function attachCase(User $actor, VAPNonConformity $case, array $source): void
    {
        abort_unless($actor->can('edit_occurrences') && $actor->can('view_occurrences'), 403);
        $record = Complaint::query()->where('lab_id', $case->lab_id)->lockForUpdate()->findOrFail($source['id']);
        if (! hash_equals($record->revision(), $source['revision']) || $record->status === 'closed' || $record->inApproval()) {
            throw ValidationException::withMessages(['source' => 'A reclamação mudou ou não admite ligações nesta fase. Volte a consultar o dossier.']);
        }
        $form = [
            'operation' => 'link', 'source_type' => 'non_conformity', 'source_id' => $case->id,
            'source_stamp' => $this->connections->source($actor, $case->lab_id, 'non_conformity', $case->id)['stamp'] ?? null,
        ];
        $record->record($actor, 'link', $this->change($actor, $record, $form));
    }

    public static function usesAction(int $lab, int $id): bool
    {
        return DB::table('complaint_links')->where('lab_id', $lab)->where('source_type', 'corrective_action')->where('source_id', $id)->exists();
    }

    private static function linksFor(VAPNonConformity $case): Builder
    {
        return DB::table('complaint_links')->where('lab_id', $case->lab_id)
            ->where(fn (Builder $links) => $links
                ->where(fn (Builder $query) => $query->where('source_type', 'non_conformity')->where('source_id', $case->id))
                ->orWhere(fn (Builder $query) => $query->where('source_type', 'corrective_action')
                    ->whereIn('source_id', $case->actions()->where('lab_id', $case->lab_id)->select('id'))));
    }

    public static function hasCase(VAPNonConformity $case): bool
    {
        return self::linksFor($case)->exists();
    }

    /** @return list<array<string,mixed>> */
    public function forCase(User $reader, VAPNonConformity $case): array
    {
        if (! $reader->can('view_occurrences')) {
            return [];
        }
        $links = self::linksFor($case)->get();
        if ($links->isEmpty()) {
            return [];
        }
        $records = Complaint::query()->where('lab_id', $case->lab_id)->whereKey($links->pluck('complaint_id'))->get()->keyBy('id');
        $dependencies = $this->load($reader, $case->lab_id, $records->modelKeys());

        return $links->filter(fn (object $link): bool => $records->has($link->complaint_id))->map(function (object $link) use ($records, $dependencies): array {
            $record = $records[$link->complaint_id];
            $check = self::check($record, $dependencies[$record->id] ?? []);

            return [
                ...$record->only(['id', 'title', 'reference']), 'url' => route('complaints.show', $record),
                'stage' => $check['outdated'] ? 'Rever encerramento' : ComplaintQuery::stage($record),
                'action_id' => $link->source_type === 'corrective_action' ? $link->source_id : null,
            ];
        })->values()->all();
    }
}
