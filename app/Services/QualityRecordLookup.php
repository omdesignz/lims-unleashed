<?php

namespace App\Services;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\QualityImprovement;
use App\Models\User;
use App\Models\VAPNonConformity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class QualityRecordLookup
{
    public function canEdit(User $actor, string $type): bool
    {
        return match ($type) {
            'audit', 'audit_check' => $actor->can(InternalAudit::MANAGE),
            'non_conformity' => $actor->can('view_occurrences') && $actor->can('edit_occurrences'),
            'improvement' => $actor->can(QualityImprovement::MANAGE),
        };
    }

    public function sources(User $user, int $lab, string $type): Builder
    {
        if ($type === 'improvement') {
            return ImprovementSources::visible($user, $lab);
        }
        $query = match ($type) {
            'audit' => InternalAudit::query(),
            'audit_check' => AuditCheck::query()->whereIn('verdict', AuditCheck::FINDINGS)
                ->whereHas('audit', fn (Builder $audit) => $audit->where('lab_id', $lab))->with('audit'),
            'non_conformity' => VAPNonConformity::query(),
        };
        $read = $type === 'non_conformity' ? $user->can('view_occurrences') : $user->canAny(InternalAudit::READ);

        return $query->where('lab_id', $lab)->when(! $read, fn (Builder $q) => $q->whereRaw('false'));
    }

    /** @return array<string,mixed> */
    public function source(string $type, Model $row): array
    {
        [$reference, $name, $url, $open] = match ($type) {
            'audit' => [$row->reference(), $row->title, route('internal-audits.show', $row), ! in_array($row->status, [InternalAudit::CANCELLED, InternalAudit::CLOSED], true)],
            'audit_check' => [$row->reference(), $row->audit->title.' · '.$row->question, $row->findingUrl(), ! $row->followed_up_at && $row->audit->status !== InternalAudit::CANCELLED],
            'non_conformity' => [$row->nc_number, $row->title, route('vap_non_conformities.show', $row), $row->status !== 'closed' && ! $row->verified_at],
            'improvement' => [$row->reference(), $row->title, $row->url(), ! in_array($row->status, ['effective', 'dismissed'], true)],
        };

        return [
            'id' => $row->id, 'type' => $type, 'reference' => $reference, 'name' => $name, 'url' => $url, 'open' => $open,
            'revision' => hash('sha256', json_encode($row->getRawOriginal(), JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function choices(User $actor, int $lab, string $type, string $term): array
    {
        abort_unless($this->canEdit($actor, $type), 403);
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $sources = $this->sources($actor, $lab, $type);
        $sources->where(function (Builder $query) use ($type, $term, $like): void {
            if ($type === 'audit_check') {
                $query->whereLike('question', $like)->orWhereLike('evidence', $like)
                    ->orWhereHas('audit', fn (Builder $audit) => $audit->whereLike('title', $like));
                if (preg_match('/^AI-(\d{0,15})(?:\.(\d{1,9}))?$/i', $term, $number)) {
                    $query->orWhere(fn (Builder $ref) => $ref->whereRaw("lpad(audit_id::text, greatest(4, length(audit_id::text)), '0') like ?", [$number[1].'%'])
                        ->when(isset($number[2]), fn (Builder $check) => $check->where('position', (int) $number[2])));
                }
            } else {
                $query->whereLike('title', $like);
                if ($type === 'non_conformity') {
                    $query->orWhereLike('nc_number', $like);
                } elseif (preg_match($type === 'audit' ? '/^AI-(\d{0,15})$/i' : '/^MC-(\d{0,15})$/i', $term, $number)) {
                    $query->orWhereRaw("lpad(id::text, greatest(4, length(id::text)), '0') like ?", [$number[1].'%']);
                }
            }
        });
        match ($type) {
            'audit' => $sources->whereNotIn('status', [InternalAudit::CANCELLED, InternalAudit::CLOSED]),
            'audit_check' => $sources->whereNull('followed_up_at'),
            'non_conformity' => $sources->where('status', '!=', 'closed')->whereNull('verified_at'),
            'improvement' => $sources->whereNotIn('status', ['effective', 'dismissed']),
        };

        return $sources->latest('id')->limit(30)->get()->map(fn (Model $row): array => $this->source($type, $row))->where('open', true)->values()->all();
    }
}
