<?php

namespace App\Services;

use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DocumentDistribution
{
    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership) {}

    private function copies(VAPFile $file, VAPFileVersion $version): Builder
    {
        return DB::table('v_file_distributions')->where('file_id', $file->id)->where('version_id', $version->id)->whereNull('withdrawn_at');
    }

    /** @param array<string,mixed> $values
     * @return list<int>
     */
    public function issue(VAPFile $file, VAPFileVersion $version, User $actor, array $values): array
    {
        $ids = array_map('intval', $values['recipient_ids']);
        $eligible = $this->ownership->eligibleUsers($file->lab_id)->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
        if (count($ids) !== $eligible->count() || in_array($actor->id, $ids, true)) {
            throw ValidationException::withMessages(['recipient_ids' => 'Escolha outras pessoas activas e verificadas deste laboratório.']);
        }
        if ($this->copies($file, $version)->whereIn('user_id', $ids)->exists() || $file->acknowledgements()
            ->where('version_id', $version->id)->whereIn('user_id', $ids)->exists()) {
            throw ValidationException::withMessages(['recipient_ids' => 'Alguém já recebeu ou confirmou esta revisão. Actualize a lista de destinatários.']);
        }

        DB::table('v_file_distributions')->insert(array_map(fn (int $id): array => [
            'file_id' => $file->id, 'version_id' => $version->id, 'user_id' => $id,
            'issued_by' => $actor->id, 'due_on' => $values['due_on'], 'instructions' => $values['instructions'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ], $ids));

        return $ids;
    }

    /** @return list<int> */
    public function remind(VAPFile $file, VAPFileVersion $version, ?int $copy): array
    {
        $copies = $this->copies($file, $version)->when($copy, fn (Builder $query) => $query->where('id', $copy))
            ->whereIn('user_id', $this->ownership->eligibleUsers($file->lab_id)->select('id'))
            ->whereNotIn('user_id', $file->acknowledgements()->where('version_id', $version->id)->select('user_id'))
            ->where(fn (Builder $query) => $query->whereNull('reminded_at')->orWhere('reminded_at', '<', today()))
            ->lockForUpdate()->get(['id', 'user_id']);

        if ($copies->isEmpty()) {
            throw ValidationException::withMessages(['distribution_id' => 'Não há leituras pendentes sem lembrete hoje.']);
        }
        $this->copies($file, $version)->whereIn('id', $copies->pluck('id'))->update(['reminded_at' => now(), 'updated_at' => now()]);

        return $copies->pluck('user_id')->all();
    }

    public function withdraw(VAPFile $file, VAPFileVersion $version, int $id, User $actor, string $reason): int
    {
        $copy = $this->copies($file, $version)->where('id', $id)->lockForUpdate()->first();
        if (! $copy) {
            throw ValidationException::withMessages(['distribution_id' => 'A entrega já não está activa.']);
        }
        $this->copies($file, $version)->where('id', $id)->update([
            'withdrawn_by' => $actor->id, 'withdrawn_at' => now(), 'withdrawal_reason' => $reason, 'updated_at' => now(),
        ]);

        return $copy->user_id;
    }

    /** @return array<string,mixed>|null */
    public function reading(VAPFile $file, ?VAPFileVersion $version, User $user, bool $names): ?array
    {
        if (! $version) {
            return null;
        }
        $copies = $this->copies($file, $version)->get()->keyBy('user_id');
        if (! $file->requires_acknowledgement && ($names ? $copies->isEmpty() : ! $copies->has($user->id))) {
            return null;
        }
        $readers = $file->readers($version);
        $read = $file->acknowledgements()->where('version_id', $version->id)->get()->toBase()->keyBy('user_id');
        $mine = $copies->get($user->id);
        $people = $names ? User::query()->whereKey($readers)->orderBy('name')->get(['id', 'name']) : collect();

        return [
            'version_id' => $version->id, 'expected' => count($readers),
            'confirmed' => $read->only($readers)->count(), 'mine' => $read->get($user->id)?->created_at,
            'asked' => in_array($user->id, $readers, true),
            'instructions' => $mine?->instructions, 'due_on' => $mine?->due_on,
            'people' => $names ? $people->map(fn (User $person): array => [
                'id' => $person->id, 'name' => $person->name, 'at' => $read->get($person->id)?->created_at,
                'due_on' => $copies->get($person->id)?->due_on,
            ])->values() : null,
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    public function register(VAPFile $file): Collection
    {
        $people = $this->ownership->eligibleUsers($file->lab_id)->select('id');
        $inForce = $file->versionInForce();

        return DB::table('v_file_distributions as d')->join('v_file_versions as v', 'v.id', '=', 'd.version_id')
            ->join('users as recipient', 'recipient.id', '=', 'd.user_id')
            ->leftJoin('users as sender', 'sender.id', '=', 'd.issued_by')
            ->leftJoin('users as revoker', 'revoker.id', '=', 'd.withdrawn_by')
            ->leftJoinSub($people, 'active', 'active.id', '=', 'd.user_id')
            ->leftJoin('v_file_acknowledgements as r', fn ($join) => $join->on('r.version_id', '=', 'v.id')
                ->on('r.user_id', '=', 'd.user_id')->on('r.file_id', '=', 'd.file_id')
                ->whereRaw('(d.withdrawn_at is null or r.created_at <= d.withdrawn_at)'))
            ->where('d.file_id', $file->id)->where('v.file_id', $file->id)->orderByDesc('d.id')
            ->get(['d.*', 'v.revision_code', 'sender.name as sender', 'recipient.name', 'active.id as member',
                'r.created_at as confirmed_at', 'revoker.name as revoker'])
            ->map(function (object $row) use ($inForce): array {
                $active = ! $row->withdrawn_at && $inForce?->id === $row->version_id;
                $pending = $active && $row->member && ! $row->confirmed_at;

                return [
                    'id' => $row->id, 'version_id' => $row->version_id, 'revision' => $row->revision_code,
                    'name' => $row->name, 'user_id' => $row->user_id, 'sender' => $row->sender, 'at' => $row->created_at,
                    'instructions' => $row->instructions, 'due_on' => $row->due_on, 'confirmed_at' => $row->confirmed_at,
                    'withdrawn_at' => $row->withdrawn_at, 'withdrawal_reason' => $row->withdrawal_reason, 'revoker' => $row->revoker,
                    'reminded_at' => $row->reminded_at, 'active' => $active, 'eligible' => (bool) $row->member,
                    'late' => $pending && $row->due_on < today()->toDateString(),
                    'remind' => $pending && (! $row->reminded_at || Carbon::parse($row->reminded_at)->lt(today())),
                ];
            });
    }
}
