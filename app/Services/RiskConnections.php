<?php

namespace App\Services;

use App\Models\AuditCheck;
use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\QualityRisk;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RiskConnections
{
    public const TYPES = [
        'audit_check' => 'Constatação de auditoria', 'non_conformity' => 'Não conformidade',
        'corrective_action' => 'Acção correctiva', 'management_review' => 'Revisão pela gestão',
        'review_decision' => 'Decisão da gestão', 'quality_objective' => 'Objectivo da qualidade',
    ];

    public const DEPENDENCIES = ['audit_check', 'non_conformity', 'corrective_action'];

    public function __construct(private readonly ReviewDecisionSources $sources) {}

    /** @return array<string,string> */
    public function available(User $user): array
    {
        return array_filter(self::TYPES, fn (string $type): bool => ReviewDecisionSources::allowed($user, ReviewDecisionSources::TOPICS[$type] ?? 'previous'), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<array<string,mixed>> */
    public function search(User $reader, int $lab, string $type, ?string $query): array
    {
        abort_unless(isset($this->available($reader)[$type]), 403);
        if (isset(ReviewDecisionSources::TOPICS[$type])) {
            return array_map($this->stamp(...), $this->sources->search($reader, $lab, ReviewDecisionSources::TOPICS[$type], $query));
        }

        $term = '%'.addcslashes(trim((string) $query), '%_\\').'%';
        $id = preg_match('/^DG-0*(\d{1,15})$/i', trim((string) $query), $number) ? (int) $number[1] : null;
        $results = $type === 'management_review'
            ? ManagementReview::query()->where('lab_id', $lab)->whereAny(['reference', 'scope'], 'ilike', $term)
            : $this->decisions($lab)->where('status', '!=', 'withdrawn')->where(fn (Builder $q) => $q->where('id', $id)->orWhereLike('decision', $term)
                ->orWhereHas('review', fn (Builder $review) => $review->whereLike('reference', $term)));

        return array_map($this->stamp(...), array_values($this->resolve($reader, $lab, [$type => $results->latest('id')->limit(25)->pluck('id')->all()])));
    }

    /** @return array<string,mixed>|null */
    public function source(User $reader, int $lab, string $type, int $id): ?array
    {
        if (! isset($this->available($reader)[$type])) {
            return null;
        }
        $entry = $this->resolve($reader, $lab, [$type => [$id]])[$type.':'.$id] ?? null;
        if (! $entry || ($type === 'review_decision' && ! $this->decisions($lab)->whereKey($id)->where('status', '!=', 'withdrawn')->exists())
            || ($type === 'non_conformity' && ! VAPNonConformity::query()->where('lab_id', $lab)->whereKey($id)->exists())
            || ($type === 'corrective_action' && ! VAPNonConformityAction::query()->where('lab_id', $lab)->whereKey($id)
                ->whereHas('nonConformity', fn (Builder $query) => $query->where('lab_id', $lab))->exists())) {
            return null;
        }

        return $this->stamp($entry);
    }

    /** @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private function stamp(array $record): array
    {
        $record['stamp'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));

        return $record;
    }

    /** @return array<string,mixed> */
    public function draft(User $reader, int $lab, string $type, int $id): array
    {
        $entry = $this->source($reader, $lab, $type, $id);
        abort_unless($entry, 404);
        $check = $type === 'audit_check' ? AuditCheck::query()->where('lab_id', $lab)->findOrFail($id) : null;
        $kind = $check?->verdict === 'opportunity' || ($type === 'review_decision' && $entry['category'] === 'improvement') ? 'opportunity' : 'risk';

        return [
            'kind' => $kind, 'source' => $entry,
            'title' => Str::limit((string) ($check?->evidence ?: $entry['title']), 190, '…'),
            'cause' => self::TYPES[$type].' '.$entry['reference'].' · '.$entry['title'].($type === 'quality_objective' ? ' · '.$entry['state'] : ''),
            'audit_check_id' => $check?->id, 'area' => in_array($type, ['review_decision', 'management_review'], true) ? 'management' : null,
        ];
    }

    /** @return Builder<ManagementReviewDecision> */
    private function decisions(int $lab): Builder
    {
        return ManagementReviewDecision::query()->where('lab_id', $lab)->whereNotNull('activated_at')
            ->whereHas('review', fn (Builder $query) => $query->where('lab_id', $lab));
    }

    /**
     * @param  array<string,list<int>>  $ids
     * @return array<string,array<string,mixed>>
     */
    private function resolve(User $reader, int $lab, array $ids): array
    {
        $types = $this->available($reader);
        $keys = array_intersect_key($ids, $types);
        $items = $this->sources->load($reader, $lab, array_intersect_key($keys, ReviewDecisionSources::TOPICS));
        if (! empty($keys['management_review'])) {
            $reviews = ManagementReview::query()->where('lab_id', $lab)->whereKey($keys['management_review'])->latest('id')
                ->get(['id', 'reference', 'scope', 'review_date', 'workflow_revision']);
            foreach ($reviews as $review) {
                $items['management_review:'.$review->id] = [
                    'type' => 'management_review', 'id' => $review->id, 'reference' => $review->reference ?: 'RG-'.$review->id,
                    'title' => Str::limit((string) $review->scope, 180), 'state' => 'Reunião de '.$review->review_date->format('d/m/Y'),
                    'url' => route('management-reviews.show', $review), 'revision' => $review->workflow_revision,
                ];
            }
        }
        if (! empty($keys['review_decision'])) {
            $decisions = $this->decisions($lab)->with('review:id,reference')->whereKey($keys['review_decision'])->latest('id')->get();
            foreach ($decisions as $decision) {
                $items['review_decision:'.$decision->id] = [
                    'type' => 'review_decision', 'id' => $decision->id, 'reference' => $decision->review->reference.' · '.$decision->reference(),
                    'title' => Str::limit($decision->decision, 180), 'state' => $decision->status === 'withdrawn' ? 'Revogada' : 'Decisão aprovada',
                    'url' => $decision->url(), 'category' => $decision->category, 'revision' => $decision->revision(),
                ];
            }
        }

        return $items;
    }

    /**
     * @param  Collection<int,QualityRisk>  $risks
     * @return array<int,list<array<string,mixed>>>
     */
    public function links(User $reader, int $lab, Collection $risks): array
    {
        if ($risks->isEmpty()) {
            return [];
        }
        $links = DB::table('quality_risk_links')->where('lab_id', $lab)->whereIntegerInRaw('risk_id', $risks->pluck('id')->all())
            ->orderBy('source_type')->orderBy('source_id')->get()->groupBy('risk_id');
        $keys = [];
        foreach ($risks as $risk) {
            $rows = $links->get($risk->id, collect());
            if ($risk->audit_check_id && ! $rows->contains(fn (object $row): bool => $row->source_type === 'audit_check' && $row->source_id === $risk->audit_check_id)) {
                $rows->push((object) ['source_type' => 'audit_check', 'source_id' => $risk->audit_check_id, 'await_resolution' => false]);
                $links->put($risk->id, $rows);
            }
            foreach ($rows as $row) {
                $keys[$row->source_type][$row->source_id] = $row->source_id;
            }
        }
        $sources = $this->resolve($reader, $lab, array_map('array_values', $keys));
        $available = $this->available($reader);

        return $links->map(fn (Collection $rows): array => $rows->map(function (object $row) use ($sources, $available): array {
            $info = ['await_resolution' => $row->await_resolution];
            if (! isset($available[$row->source_type])) {
                return [...$info, 'restricted' => true];
            }
            $source = $sources[$row->source_type.':'.$row->source_id] ?? ['type' => $row->source_type, 'id' => $row->source_id, 'missing' => true];

            return [...$source, ...$info, 'label' => self::TYPES[$row->source_type]];
        })->all())->all();
    }

    /**
     * @param  list<array<string,mixed>>  $links
     * @return array{blocked:bool,outdated:bool,source_revision:?string,restricted:bool}
     */
    public static function check(QualityRisk $risk, array $links): array
    {
        $dependencies = collect($links)->where('await_resolution', true);
        $restricted = $dependencies->contains('restricted', true);
        $blocked = $dependencies->contains(fn (array $source): bool => ! ($source['ready'] ?? false));
        $versions = $dependencies->mapWithKeys(fn (array $row): array => [
            ($row['type'] ?? '').':'.($row['id'] ?? '') => $row['revision'] ?? null,
        ])->sortKeys();
        $revision = $versions->isEmpty() ? null : hash('sha256', $versions->toJson(JSON_THROW_ON_ERROR));

        return [
            'source_revision' => $restricted ? null : $revision, 'restricted' => $restricted, 'blocked' => $blocked,
            'outdated' => ! $restricted && $risk->decided() && ($blocked || $risk->checked_sources !== $revision),
        ];
    }

    /** @return list<array{risk_id:int,source_type:string,source_id:int}> */
    public function reverse(int $lab, string $type, array $ids, ?string $second = null, array $other = []): array
    {
        if (! $ids && ! $other) {
            return [];
        }
        $rows = DB::table('quality_risk_links')->where('lab_id', $lab)
            ->where(function ($query) use ($type, $ids, $second, $other): void {
                $query->where(fn ($query) => $query->where('source_type', $type)->whereIntegerInRaw('source_id', $ids));
                if ($second && $other) {
                    $query->orWhere(fn ($query) => $query->where('source_type', $second)->whereIntegerInRaw('source_id', $other));
                }
            })->get(['risk_id', 'source_type', 'source_id'])->map(fn (object $link): array => (array) $link);
        if ($type === 'audit_check') {
            $rows = $rows->concat(QualityRisk::query()->where('lab_id', $lab)->whereIntegerInRaw('audit_check_id', $ids)
                ->get(['id', 'audit_check_id'])->map(fn (QualityRisk $risk): array => [
                    'risk_id' => $risk->id, 'source_type' => $type, 'source_id' => $risk->audit_check_id,
                ]));
        }

        return $rows->unique(fn (array $row): string => implode(':', $row))->values()->all();
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array{source_type:string,source_id:int,source_reference:?string,await_resolution:bool}
     */
    public function connect(User $actor, QualityRisk $risk, array $data, string $operation = 'link'): array
    {
        $type = $data['source_type'];
        $id = (int) $data['source_id'];
        abort_unless(isset($this->available($actor)[$type]), 403);
        $key = ['lab_id' => $risk->lab_id, 'risk_id' => $risk->id, 'source_type' => $type, 'source_id' => $id];
        $found = DB::table('quality_risk_links')->where($key);
        $original = $type === 'audit_check' && $risk->audit_check_id === $id;
        $source = $this->source($actor, $risk->lab_id, $type, $id);
        $detail = ['source_type' => $type, 'source_id' => $id, 'source_reference' => $source['reference'] ?? null];
        if ($operation === 'unlink') {
            $required = (bool) $found->value('await_resolution');
            if (! $found->delete() && ! $original) {
                throw ValidationException::withMessages(['source_id' => 'A ligação já não existe.']);
            }
            if ($original) {
                $risk->audit_check_id = null;
            }

            return [...$detail, 'await_resolution' => $required];
        }
        if (! $source || (isset($data['source_stamp']) && $source['stamp'] !== $data['source_stamp'])) {
            throw ValidationException::withMessages(['source_id' => 'A origem não está disponível ou mudou. Volte a consultá-la.']);
        }
        $required = (bool) ($data['await_resolution'] ?? false);
        if ($required && ! in_array($type, self::DEPENDENCIES, true)) {
            throw ValidationException::withMessages(['await_resolution' => 'Esta origem serve apenas de referência.']);
        }
        if ($operation === 'condition') {
            $current = $found->value('await_resolution');
            if (($current === null && ! $original) || (bool) $current === $required) {
                throw ValidationException::withMessages(['source_id' => 'A ligação mudou ou já tem esta condição. Consulte a versão actual.']);
            }
            DB::table('quality_risk_links')->updateOrInsert($key, ['await_resolution' => $required]);

            return [...$detail, 'await_resolution' => $required];
        }
        if ($found->exists() || $original || ($type === 'review_decision' && ManagementReviewDecision::query()->whereKey($id)
            ->where('source_type', 'risk')->where('source_id', $risk->id)->exists())) {
            throw ValidationException::withMessages(['source_id' => 'O registo já está associado.']);
        }
        DB::table('quality_risk_links')->insert([...$key, 'await_resolution' => $required]);
        if ($type === 'audit_check' && ! $risk->audit_check_id) {
            $risk->audit_check_id = $id;
        }

        return [...$detail, 'await_resolution' => $required];
    }
}
