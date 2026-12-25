<?php

namespace App\Services;

use App\Models\User;
use App\Models\VAPFile;
use App\Models\VAPFileVersion;
use App\Support\DocumentControlNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DocumentQualityLinks
{
    public const REQUESTS = ['create', 'change'];

    public const TYPES = [
        'audit' => 'Auditoria interna', 'audit_check' => 'Constatação de auditoria',
        'non_conformity' => 'Não conformidade', 'improvement' => 'Melhoria contínua',
    ];

    public function __construct(private readonly LaboratoryWorkflowOwnership $ownership, private readonly DocumentControlNotifier $notifier, private readonly QualityRecordLookup $lookup) {}

    private static function links(int $lab, string $type): Query
    {
        return DB::table('v_file_quality_links')->where('lab_id', $lab)->where('source_type', $type);
    }

    /** @param list<int> $ids
     * @return list<int>
     */
    public static function pending(int $lab, string $type, array $ids): array
    {
        return self::links($lab, $type)->whereIn('source_id', $ids)->whereIn('purpose', self::REQUESTS)->whereNull('outcome')
            ->distinct()->pluck('source_id')->all();
    }

    public static function ensureAnswered(int $lab, string $type, int $id, string $field): void
    {
        if (self::pending($lab, $type, [$id])) {
            throw ValidationException::withMessages([$field => 'Há pedidos de revisão documental por responder. Registe a decisão em Documentos associados.']);
        }
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function linkedIds(int $lab, string $type, array $ids): array
    {
        return self::links($lab, $type)->whereIn('source_id', $ids)
            ->where(fn (Query $q) => $q->whereNull('outcome')->orWhereNot('outcome', 'withdrawn'))->distinct()->pluck('source_id')->all();
    }

    /** @return Collection<int,object> */
    public function requests(User $user, int $lab): Collection
    {
        $visible = VAPFile::query()->where('lab_id', $lab)->workspace($user)->select('id');
        $rows = DB::table('v_file_quality_links as link')->join('v_files as f', 'f.id', '=', 'link.file_id')
            ->where('link.lab_id', $lab)->whereIn('link.purpose', self::REQUESTS)->whereNull('link.outcome')->whereIn('link.file_id', $visible)
            ->orderBy('link.due_on')->get(['link.purpose', 'link.source_type', 'link.source_id', 'link.file_id', 'link.due_on', 'f.document_number', 'f.name']);

        return $rows->groupBy('source_type')->flatMap(function (Collection $links, string $type) use ($user, $lab): Collection {
            $allowed = $this->lookup->sources($user, $lab, $type)->whereKey($links->pluck('source_id')->all())->pluck('id');

            return $links->whereIn('source_id', $allowed);
        })->sortBy('due_on')->values();
    }

    /** @return array<string,mixed>|null */
    private function document(VAPFile $file): ?array
    {
        $version = $file->versionInForce();
        if (! $version) {
            return null;
        }

        return [
            'id' => $file->id, 'version_id' => $version->id, 'revision' => $version->revision_code,
            'name' => $version->issue['name'] ?? $file->name, 'reference' => data_get($version->issue, 'document_number', $file->document_number),
            'url' => route('file-manager.show', [$file, 'version' => $version->id]),
        ];
    }

    /** @param array<string,mixed> $values
     * @return list<array<string,mixed>>
     */
    public function choices(User $actor, array $values): array
    {
        $lab = (int) $values['context_lab_id'];
        $type = $values['source_type'];
        abort_unless($this->lookup->canEdit($actor, $type), 403);
        $term = trim((string) ($values['term'] ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';
        $files = VAPFile::query()->where('lab_id', $lab)->where('type', 'file')->catalogue()->where('catalogue_is_controlled', true)->visibleTo($actor)->issued();
        if (isset($values['source_id'])) {
            $source = $this->lookup->source($type, $this->lookup->sources($actor, $lab, $type)->findOrFail($values['source_id']));
            abort_unless($source['open'], 403);

            return $files->where(fn (Builder $q) => $q->whereLike('catalogue_document_number', $like)->orWhereLike('catalogue_name', $like)->orWhereLike('catalogue_category', $like))
                ->with('versions')->orderBy('catalogue_document_number')->orderBy('catalogue_name')->limit(30)->get()
                ->map(fn (VAPFile $file): ?array => $this->document($file))->filter()->values()->all();
        }
        $files->findOrFail($values['file_id']);

        return $this->lookup->choices($actor, $lab, $type, $term);
    }

    /** @param array<string,mixed> $values */
    public function openDraft(User $user, VAPFile $file, array $values): void
    {
        $type = $values['source_type'];
        $actor = $this->ownership->eligibleUsers($file->lab_id)->lockForUpdate()->find($user->id);
        abort_unless($actor && $this->lookup->canEdit($actor, $type), 403);
        $record = $this->lookup->sources($actor, $file->lab_id, $type)->lockForUpdate()->findOrFail($values['source_id']);
        $source = $this->lookup->source($type, $record);
        if (! $source['open'] || ! hash_equals($source['revision'], $values['source_revision'])) {
            throw ValidationException::withMessages(['origin' => 'O registo da qualidade mudou. Actualize a página antes de criar o documento.']);
        }

        $id = $this->attach($actor, $file, $file->workingVersion(), $source, 'create', $values);
        $file->recordControl('quality_link', 'Rascunho criado a partir de um registo da qualidade.', ['link_id' => $id]);
    }

    /**
     * @param  array<string,mixed>  $source
     * @param  array<string,mixed>  $values
     */
    private function attach(User $actor, VAPFile $file, VAPFileVersion $version, array $source, string $purpose, array $values): int
    {
        return DB::table('v_file_quality_links')->insertGetId([
            'lab_id' => $file->lab_id, 'file_id' => $file->id, 'version_id' => $version->id,
            'source_type' => $source['type'], 'source_id' => $source['id'], 'purpose' => $purpose,
            'reason' => $values['reason'], 'created_by' => $actor->id, 'due_on' => $values['due_on'] ?? null,
            'periodic_reviews' => $version->periodic_reviews, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $values */
    public function record(User $user, array $values): void
    {
        $lab = (int) $values['context_lab_id'];
        $type = $values['source_type'];
        $op = $values['operation'];
        $file = DB::transaction(function () use ($user, $values, $lab, $type, $op): VAPFile {
            $actor = $this->ownership->eligibleUsers($lab)->lockForUpdate()->find($user->id);
            abort_unless($actor, 403);
            $model = $this->lookup->sources($actor, $lab, $type)->lockForUpdate()->findOrFail($values['source_id']);
            $source = $this->lookup->source($type, $model);
            $file = VAPFile::query()->where('lab_id', $lab)->where('type', 'file')->visibleTo($actor)->lockForUpdate()->findOrFail($values['file_id']);
            $current = $file->versionInForce();
            $edit = $this->lookup->canEdit($actor, $type);
            abort_unless($edit || ($op === 'respond' && $file->canBeApprovedBy($actor)), 403);
            if ($op !== 'withdraw' && (! $current || $current->id !== $values['version_id'] || ! $current->intact())) {
                throw ValidationException::withMessages(['version_id' => 'A revisão em vigor mudou ou não está disponível. Confirme o documento.']);
            }
            if (! $source['open']) {
                throw ValidationException::withMessages(['source_id' => 'O registo já foi concluído. Consulte o histórico.']);
            }
            $links = self::links($lab, $type)->where('source_id', $model->id)->where('file_id', $file->id);
            if ($op === 'link') {
                if (! ($current->issue['is_controlled'] ?? $file->is_controlled) || ! hash_equals($source['revision'], $values['source_revision'])) {
                    throw ValidationException::withMessages(['source_id' => 'O registo ou o documento mudou. Actualize a página.']);
                }
                $purpose = $values['purpose'];
                if ($type === 'audit' && $purpose === 'change') {
                    throw ValidationException::withMessages(['purpose' => 'Peça a alteração a partir de uma constatação da auditoria.']);
                }
                if ($links->whereIn('purpose', $purpose === 'reference' ? ['reference'] : self::REQUESTS)->whereNull('outcome')
                    ->when($purpose === 'reference', fn (Query $q) => $q->where('version_id', $current->id))->exists()) {
                    throw ValidationException::withMessages(['version_id' => 'Já existe uma ligação deste tipo para o documento.']);
                }
                $id = $this->attach($actor, $file, $current, $source, $purpose, $values);
            } else {
                $link = $links->where('id', $values['link_id'])->whereNull('outcome')->lockForUpdate()->first();
                if (! $link) {
                    throw ValidationException::withMessages(['link_id' => 'A ligação mudou ou já foi decidida.']);
                }
                $id = $link->id;
                $outcome = $op === 'withdraw' ? 'withdrawn' : $this->evidence($link, $current);
                if (! $outcome) {
                    throw ValidationException::withMessages(['version_id' => 'Confirme uma nova revisão em vigor ou uma revisão periódica posterior ao pedido.']);
                }
                $links->update(['outcome' => $outcome, 'resolution' => $values['reason'], 'response_version_id' => $op === 'respond' ? $current->id : null,
                    'resolved_by' => $actor->id, 'resolved_at' => now(), 'updated_at' => now()]);
            }
            $file->recordControl('quality_'.$op, match ($op) {
                'link' => $values['purpose'] === 'change' ? 'Recebeu um pedido de revisão documental.' : 'Registou uma referência documental.', 'respond' => 'Respondeu a um pedido de revisão documental.', 'withdraw' => 'Retirou uma ligação à qualidade.',
            }, ['link_id' => $id, 'revision_code' => $current?->revision_code]);

            return $file;
        }, 3);
        if ($op === 'link' && ($values['purpose'] ?? null) === 'change') {
            rescue(fn () => $this->notifier->send($file, $file->versionInForce(), $user, 'change', [$file->owner_id, $file->created_by]));
        }
    }

    private function evidence(object $link, ?VAPFileVersion $current): ?string
    {
        if (! $current || ($current->issue['is_controlled'] ?? true) === false || ! in_array($link->purpose, self::REQUESTS, true) || $link->outcome) {
            return null;
        }
        if ($link->purpose === 'create') {
            return 'issued';
        }
        if ($current->id === $link->version_id) {
            return $current->periodic_reviews > $link->periodic_reviews ? 'unchanged' : null;
        }

        if ($current->approved_at?->gte($link->created_at)) {
            return 'revised';
        }

        return $current->last_reviewed_at?->gte($link->created_at) ? 'unchanged' : null;
    }

    /** @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public function panels(User $user, int $lab, string $type, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $sources = $this->lookup->sources($user, $lab, $type)->whereKey($ids)->get()->keyBy('id');
        $links = self::links($lab, $type)->whereIn('source_id', $sources->modelKeys())->latest('id')->get();
        $files = $links->isEmpty() ? collect() : VAPFile::query()->where('lab_id', $lab)->visibleTo($user)
            ->with(['versions', 'permissions'])->whereKey($links->pluck('file_id')->unique()->all())->get()->keyBy('id');
        $authors = $this->authors($links);
        $edit = $this->lookup->canEdit($user, $type) && ! session()->has('impersonate');

        return $sources->mapWithKeys(function (Model $row) use ($lab, $type, $files, $user, $links, $authors, $edit): array {
            $source = $this->lookup->source($type, $row);
            $related = $links->where('source_id', $row->id);
            $entries = $related->map(function (object $link) use ($files, $user, $source, $authors): ?array {
                $file = $files->get($link->file_id);

                return $file ? $this->entry($user, $file, $link, $source, $authors) : null;
            })->filter()->values();
            $blocked = $related->whereIn('purpose', self::REQUESTS)->whereNull('outcome')->isNotEmpty();

            return [$row->id => ['lab_id' => $lab, 'today' => today()->toDateString(), 'source' => $source, 'entries' => $entries, 'blocked' => $blocked,
                'can_link' => $edit && $source['open'], 'types' => [$type => self::TYPES[$type]]]];
        })->all();
    }

    /** @return array<string,mixed>|null */
    public function panel(User $user, int $lab, string $type, int $id): ?array
    {
        return $this->panels($user, $lab, $type, [$id])[$id] ?? null;
    }

    /** @return array<string,mixed> */
    public function forFile(User $actor, VAPFile $file): array
    {
        $links = DB::table('v_file_quality_links')->where('lab_id', $file->lab_id)->where('file_id', $file->id)->latest('id')->get();
        $authors = $this->authors($links);
        $entries = $links->groupBy('source_type')->flatMap(function (Collection $rows, string $type) use ($actor, $file, $authors): Collection {
            $records = $this->lookup->sources($actor, $file->lab_id, $type)->whereKey($rows->pluck('source_id')->unique()->all())->get()->keyBy('id');

            return $rows->map(function (object $link) use ($type, $records, $actor, $file, $authors): ?array {
                $row = $records->get($link->source_id);

                return $row ? $this->entry($actor, $file, $link, $this->lookup->source($type, $row), $authors) : null;
            })->filter();
        })->sortByDesc('pending')->values();
        $types = array_filter(self::TYPES, fn (string $type): bool => $this->lookup->canEdit($actor, $type), ARRAY_FILTER_USE_KEY);
        $document = $this->document($file);

        return ['lab_id' => $file->lab_id, 'today' => today()->toDateString(), 'document' => $document, 'entries' => $entries, 'types' => $types,
            'can_link' => ! session()->has('impersonate') && $document && ($file->versionInForce()->issue['is_controlled'] ?? $file->is_controlled) && $types,
            'blocked' => $entries->contains('pending', true)];
    }

    /** @return Collection<int,string> */
    private function authors(Collection $links): Collection
    {
        return $links->isEmpty() ? collect() : User::query()->whereKey($links->pluck('created_by')->merge($links->pluck('resolved_by'))->filter()->unique()->all())->pluck('name', 'id');
    }

    /** @param array<string,mixed> $source
     * @return array<string,mixed>
     */
    private function entry(User $actor, VAPFile $file, object $link, array $source, Collection $authors): array
    {
        $current = $file->versionInForce();
        $version = $file->versions->firstWhere('id', $link->version_id);
        $response = $file->versions->firstWhere('id', $link->response_version_id);
        $manager = $this->lookup->canEdit($actor, $link->source_type);
        $editable = ! session()->has('impersonate') && $source['open'] && ! $link->outcome;
        $pending = in_array($link->purpose, self::REQUESTS, true) && ! $link->outcome;
        $fileUrl = fn (VAPFileVersion $v): string => route('file-manager.show', [$file, 'version' => $v->id]);

        return [
            'id' => $link->id, 'source' => $source, 'file_id' => $file->id, 'version_id' => $link->version_id,
            'name' => $version->issue['name'] ?? $file->name, 'reference' => data_get($version->issue, 'document_number', $file->document_number),
            'revision' => $version->revision_code, 'issued' => $this->document($file),
            'url' => $file->allowsRevision($actor, $version) ? $fileUrl($version) : null,
            'purpose' => $link->purpose, 'reason' => $link->reason, 'by' => $authors->get($link->created_by), 'at' => $link->created_at,
            'due_on' => $link->due_on, 'outcome' => $link->outcome, 'resolution' => $link->resolution,
            'resolved_by' => $authors->get($link->resolved_by), 'resolved_at' => $link->resolved_at,
            'response' => $response?->revision_code,
            'response_url' => $response && $file->allowsRevision($actor, $response) ? $fileUrl($response) : null,
            'evidence' => $this->evidence($link, $current), 'pending' => $pending,
            'late' => $pending && $link->due_on < today()->toDateString(),
            'can_respond' => $editable && $pending && ($manager || $file->canBeApprovedBy($actor)),
            'can_withdraw' => $editable && $manager,
        ];
    }
}
