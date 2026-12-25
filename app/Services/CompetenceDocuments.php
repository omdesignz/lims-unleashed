<?php

namespace App\Services;

use App\Models\CompetencePlan;
use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileAcknowledgement;
use App\Models\VAPFileVersion;
use App\Support\DocumentControlNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CompetenceDocuments
{
    public function __construct(private readonly DocumentDistribution $distribution, private readonly DocumentControlNotifier $notifier) {}

    /** @return array<string,mixed> */
    private function option(VAPFile $file, VAPFileVersion $version, User $actor): array
    {
        return [
            'id' => $version->id, 'file_id' => $file->id, 'code' => data_get($version->issue, 'document_number', $file->document_number),
            'name' => $version->issue['name'] ?? $file->name, 'revision' => $version->revision_code,
            'url' => route('file-manager.show', [$file, 'version' => $version->id]),
            'can_distribute' => $file->canBeApprovedBy($actor),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function choices(User $actor, int $lab, string $term, ?string $version = null): array
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';

        return VAPFile::query()->where('lab_id', $lab)->where('type', 'file')->visibleTo($actor)->issued()->catalogue()
            ->where('catalogue_is_controlled', true)
            ->when($version, fn (Builder $files) => $files->whereHas('versions', fn (Builder $query) => $query->whereKey($version)))
            ->where(fn (Builder $files) => $files->whereLike('catalogue_name', $like)->orWhereLike('catalogue_document_number', $like)
                ->orWhereLike('catalogue_category', $like))
            ->with(['versions', 'permissions'])->orderBy('catalogue_document_number')->orderBy('catalogue_name')->limit(30)->get()
            ->map(function (VAPFile $file) use ($version, $actor): ?array {
                $issued = $file->versionInForce();

                return $issued && (! $version || $issued->id === $version) ? $this->option($file, $issued, $actor) : null;
            })->filter()->values()->all();
    }

    /** @param list<string> $ids
     * @return Collection<string,VAPFile>
     */
    public function select(User $actor, int $lab, array $ids): Collection
    {
        if (! $ids) {
            return collect();
        }
        $files = VAPFile::query()->where('lab_id', $lab)->where('type', 'file')->visibleTo($actor)
            ->whereHas('versions', fn (Builder $query) => $query->whereKey($ids))
            ->orderBy('id')->lockForUpdate()->with(['versions', 'permissions'])->get()->keyBy('id');
        if ($files->count() !== count($ids)) {
            throw ValidationException::withMessages(['document_version_ids' => 'Escolha uma única revisão em vigor de cada documento acessível.']);
        }
        foreach ($files as $file) {
            $this->assertValid($file, $ids);
        }

        return $files;
    }

    /** @param list<string> $ids */
    private function assertValid(?VAPFile $file, array $ids): VAPFileVersion
    {
        $edition = $file?->versionInForce();
        if (! $edition || ! in_array($edition->id, $ids, true) || ! ($edition->issue['is_controlled'] ?? $file->is_controlled) || ! $edition->intact()) {
            throw ValidationException::withMessages(['document_version_ids' => 'Uma revisão mudou ou está indisponível. Confirme os documentos em vigor.']);
        }

        return $edition;
    }

    /** @param Collection<string,VAPFile> $files
     * @return array<string,string>
     */
    public function replace(CompetencePlan $plan, Collection $files, bool $review = false): array
    {
        $existing = DB::table('competence_documents')->where('plan_id', $plan->id)->whereNull('replaced_at')->lockForUpdate()->get()->keyBy('file_id');
        if ($review && ($existing->isEmpty() || $files->keys()->sort()->values()->all() !== $existing->keys()->sort()->values()->all())) {
            throw ValidationException::withMessages(['document_version_ids' => 'Confirme as edições actuais dos mesmos documentos. Uma mudança de âmbito exige nova formação.']);
        }
        $keep = $files->map(fn (VAPFile $file): string => $file->versionInForce()->id);
        $previous = $existing->pluck('version_id');
        if ($previous->sort()->values()->all() === $keep->sort()->values()->all() && $plan->events) {
            throw ValidationException::withMessages(['document_version_ids' => 'Não há alterações nas revisões seleccionadas.']);
        }
        DB::table('competence_documents')->where('plan_id', $plan->id)->whereNull('replaced_at')
            ->whereNotIn('version_id', $keep)->update(['replaced_at' => now(), 'updated_at' => now()]);
        foreach ($files as $file) {
            $issued = $file->versionInForce();
            if (! $previous->contains($issued->id)) {
                DB::table('competence_documents')->insert([
                    'plan_id' => $plan->id, 'file_id' => $file->id, 'version_id' => $issued->id, 'revision_code' => $issued->revision_code,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $review ? $this->verify($plan, true) : [];
    }

    /** @return array<string,string> Verified reading time for each required revision. */
    public function verify(CompetencePlan $plan, bool $reading, ?string $assessedOn = null): array
    {
        $links = DB::table('competence_documents')->where('plan_id', $plan->id)->whereNull('replaced_at')->orderBy('file_id')->get();
        if ($links->isEmpty()) {
            return [];
        }
        $files = VAPFile::query()->where('lab_id', $plan->lab_id)->whereKey($links->pluck('file_id')->all())->orderBy('id')->lockForUpdate()->with('versions')->get()->keyBy('id');
        $receipts = $reading ? VAPFileAcknowledgement::query()->where('user_id', $plan->user_id)
            ->whereIn('version_id', $links->pluck('version_id'))->orderBy('version_id')->lockForUpdate()
            ->get(['version_id', 'file_id', 'created_at'])->keyBy('version_id') : collect();
        $proof = [];
        foreach ($links as $link) {
            $edition = $this->assertValid($files->get($link->file_id), [$link->version_id]);
            if (! $reading) {
                continue;
            }
            $receipt = $receipts->get($edition->id);
            if (! $receipt || $receipt->file_id !== $link->file_id) {
                throw ValidationException::withMessages(['document_version_ids' => 'A pessoa em formação ainda não confirmou a leitura de todas as revisões em vigor.']);
            }
            if ($assessedOn && $receipt->created_at->toDateString() > $assessedOn) {
                throw ValidationException::withMessages(['assessed_on' => 'A avaliação não pode preceder a confirmação das leituras obrigatórias.']);
            }
            $proof[$edition->id] = $receipt->created_at->toIso8601String();
        }

        return $proof;
    }

    public function distribute(CompetencePlan $plan, User $actor, string $version, string $due): void
    {
        $file = $this->select($actor, $plan->lab_id, [$version])->sole();
        abort_unless($file->canBeApprovedBy($actor), 403);
        if (! DB::table('competence_documents')->where('plan_id', $plan->id)->whereNull('replaced_at')->where('file_id', $file->id)->exists()) {
            throw ValidationException::withMessages(['version_id' => 'Este documento não pertence ao plano.']);
        }
        $this->issue($file, $actor, [$plan->user_id], $due, $plan);
    }

    /**
     * @param  Collection<string,VAPFile>  $files  Locked, in-force revisions selected at enrolment.
     * @param  list<int>  $trainees
     * @return array<int,list<string>>
     */
    public function distributeAtEnrolment(Collection $files, User $actor, array $trainees, string $due): array
    {
        if (in_array($actor->id, $trainees, true)) {
            throw ValidationException::withMessages(['issue_readings' => 'A distribuição tem de ser feita por outra pessoa. Guarde o plano sem enviar as cópias.']);
        }
        $sent = [];
        foreach ($files as $file) {
            if (! $file->canBeApprovedBy($actor)) {
                throw ValidationException::withMessages(['issue_readings' => 'Não pode distribuir todas as revisões. Guarde o plano sem enviar as cópias.']);
            }
            $version = $file->versionInForce()->id;
            $existing = DB::table('v_file_distributions')->where('file_id', $file->id)->where('version_id', $version)
                ->whereIn('user_id', $trainees)->whereNull('withdrawn_at')->pluck('user_id');
            $read = $file->acknowledgements()->where('version_id', $version)->whereIn('user_id', $trainees)->pluck('user_id');
            $pending = array_values(array_diff($trainees, $existing->all(), $read->all()));
            if ($pending === []) {
                continue;
            }
            $this->issue($file, $actor, $pending, $due);
            foreach ($pending as $id) {
                $sent[$id][] = $version;
            }
        }

        return $sent;
    }

    /** @param list<int> $recipients */
    private function issue(VAPFile $file, User $actor, array $recipients, string $due, ?CompetencePlan $plan = null): void
    {
        $issue = $file->versionInForce();
        $ids = $this->distribution->issue($file, $issue, $actor, [
            'recipient_ids' => $recipients, 'due_on' => $due,
            'instructions' => 'Leia e confirme esta revisão para a formação'.($plan ? ' '.$plan->reference() : '').'.',
        ]);
        $file->recordControl('distributed', 'Distribuiu uma revisão para formação.', [
            'revision_code' => $issue->revision_code, 'recipient_ids' => $ids, 'due_on' => $due, 'plan_id' => $plan?->id,
        ]);
        DB::afterCommit(fn () => rescue(fn () => $this->notifier->send($file, $issue, $actor, 'issue', $ids, date('d/m/Y', strtotime($due)))));
    }

    /** @param Collection<int,CompetencePlan> $plans
     * @return Collection<int,Collection<int,array<string,mixed>>>
     */
    public function rows(Collection $plans, User $user, int $lab): Collection
    {
        $plans = $plans->keyBy('id');
        $links = DB::table('competence_documents')->whereIn('plan_id', $plans->keys())->whereNull('replaced_at')->orderBy('id')->get();
        if ($links->isEmpty()) {
            return collect();
        }
        $ids = $links->pluck('file_id')->unique()->all();
        $files = VAPFile::query()->where('lab_id', $lab)->whereKey($ids)->with(['versions', 'permissions'])->get()->keyBy('id');
        $accessible = VAPFile::query()->where('lab_id', $lab)->whereKey($ids)->visibleTo($user)->pluck('id');
        $read = DB::table('v_file_acknowledgements')->whereIn('file_id', $ids)->whereIn('user_id', $plans->pluck('user_id'))->get()
            ->keyBy(fn (object $row): string => $row->user_id.'|'.$row->version_id);
        $sent = DB::table('v_file_distributions')->whereIn('file_id', $ids)->whereIn('user_id', $plans->pluck('user_id'))->whereNull('withdrawn_at')->get()
            ->keyBy(fn (object $row): string => $row->user_id.'|'.$row->version_id);

        return $links->map(function (object $link) use ($files, $plans, $read, $sent, $accessible, $user): array {
            $file = $files->get($link->file_id);
            $plan = $plans->get($link->plan_id);
            $version = $file?->versionInForce();
            $current = $version && ($version->issue['is_controlled'] ?? $file->is_controlled) ? $version : null;
            $visible = $file && $accessible->contains($link->file_id);
            $key = $plan->user_id.'|'.$current?->id;
            $edition = $file?->versions->firstWhere('id', $link->version_id);

            return [
                'plan_id' => $link->plan_id, 'revision' => $link->revision_code, 'changed' => $current?->id !== $link->version_id,
                'current' => $visible && $current ? $this->option($file, $current, $user) : null,
                'assigned' => $visible && $edition && ($current?->is($edition) || $file->canBeReadBy($user)) ? $this->option($file, $edition, $user) : null,
                'read_at' => $read->get($key)?->created_at, 'sent' => $sent->has($key), 'due_on' => $sent->get($key)?->due_on,
                'can_confirm' => $visible && $current && $plan->user_id === $user->id && ! $read->has($key)
                    && ($sent->has($key) || ($file->requires_acknowledgement && in_array($user->id, $file->readers($current), true))),
                'can_send' => $current && $visible && $file->canBeApprovedBy($user) && CompetencePlan::manages($user)
                    && $user->id !== $plan->user_id && ! $sent->has($key) && ! $read->has($key)
                    && in_array($plan->status, [...CompetencePlan::OPEN, 'authorized', 'suspended'], true),
            ];
        })->groupBy('plan_id');
    }

    /** @return array<string,mixed> */
    public function panel(VAPFile $file, User $user): array
    {
        $current = $file->versionInForce();
        $new = $current && ($current->issue['is_controlled'] ?? $file->is_controlled) && CompetencePlan::manages($user);
        $links = DB::table('competence_documents')->where('file_id', $file->id)->whereNull('replaced_at')->get()->keyBy('plan_id');
        $plans = CompetencePlan::query()->visibleTo($user, $file->lab_id)->whereKey($links->keys()->all())
            ->with(['trainee:id,name', 'qualification'])->latest('id')->get();

        return [
            'new_url' => $new ? route('competence-matrix.index', ['document_version_id' => $current->id]) : null,
            'entries' => $plans->map(fn (CompetencePlan $plan): array => [
                ...CompetenceSources::summary($plan), 'revision' => $links[$plan->id]->revision_code,
                'changed' => $links[$plan->id]->version_id !== $current?->id,
            ])->values(),
        ];
    }
}
