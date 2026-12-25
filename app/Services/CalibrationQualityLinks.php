<?php

namespace App\Services;

use App\Models\CalibrationTraceIssue;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CalibrationQualityLinks
{
    /** @param array<string,mixed> $values */
    public function recordLot(int $lab, int $user, int $entry, array $values): void
    {
        DB::transaction(function () use ($lab, $user, $entry, $values): void {
            $actor = app(LaboratoryWorkflowMutationAccess::class)->operator($user, $lab, 'edit_samples');
            abort_unless(! session()->has('impersonate') && $actor->can('view_samples') && $actor->can('view_calibrations'), 403);
            $lot = VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()->lockForUpdate()->findOrFail($entry);
            $review = app(InternalQualityControlReview::class);
            abort_unless($review->appliesTo($lot), 404);
            $gate = $review->inspect($lot)['gate'];
            if (! $gate['can_change'] || ! hash_equals($gate['revision'], $values['revision'])) {
                throw ValidationException::withMessages(['revision' => 'A ficha de CQ mudou ou já não admite alterações. Actualize a página.']);
            }
            if ($lot->received_at && $lot->received_at->toDateString() > $values['used_on']) {
                throw ValidationException::withMessages(['used_on' => 'A utilização não pode ser anterior à recepção do lote.']);
            }
            $usage = app(CalibrationTraceUsage::class);
            $ids = array_map('intval', $values['reference_ids']);
            $usage->resolve($lab, $ids, $values['used_on']);
            if (DB::table('calibration_trace_uses')->where('lab_id', $lab)->where('sample_entry_id', $lot->id)
                ->where('used_on', $values['used_on'])->whereIn('reference_id', $ids)->exists()) {
                throw ValidationException::withMessages(['reference_ids' => 'Já existe uma utilização deste certificado nesta data.']);
            }
            $usage->record($lab, $ids, $user, $values['used_on'], ['purpose' => $values['purpose'], 'sample_entry_id' => $lot->id]);
            self::recheck($lab, [$lot->id]);
        });
    }

    public static function flag(CalibrationTraceIssue $issue): void
    {
        $ids = $issue->affected['lots'] ?? [];
        if ($ids) {
            DB::table('calibration_trace_impacts')->insert(array_map(fn (int $id): array => ['issue_id' => $issue->id, 'sample_entry_id' => $id], $ids));
            self::recheck($issue->lab_id, $ids);
        }
    }

    /** @param list<int> $ids */
    private static function recheck(int $lab, array $ids): void
    {
        if ($ids) {
            VAPSampleEntry::where('lab_id', $lab)->internalRawMaterialQualityControl()->whereKey($ids)
                ->whereNull('qc_recheck_required_at')->whereIn('client_submitted_info->qc_release->decision', ['released', 'trend_recorded'])
                ->toBase()->update(['qc_recheck_required_at' => now()]);
        }
    }

    private static function linked(): Query
    {
        return DB::table('calibration_trace_impacts as ti')
            ->join('calibration_trace_issues as trace', 'trace.id', '=', 'ti.issue_id')
            ->leftJoin('v_non_conformities as tn', fn (JoinClause $join) => $join->on('tn.id', 'trace.non_conformity_id')->on('tn.lab_id', 'trace.lab_id'));
    }

    public static function pendingForQueue(): Query
    {
        return self::linked()->whereColumn('trace.lab_id', 'sample_entries.lab_id')
            ->whereColumn('ti.sample_entry_id', 'sample_entries.id')
            ->where(fn (Query $q) => $q->whereNull('trace.verified_at')
                ->orWhere(fn (Query $case) => $case->whereNotNull('trace.non_conformity_id')->whereNull('tn.verified_at')));
    }

    /** @return Collection<int,object> */
    public static function forLot(VAPSampleEntry $entry): Collection
    {
        $uses = DB::table('calibration_trace_uses as u')->where('u.lab_id', $entry->lab_id)->where('u.sample_entry_id', $entry->id)
            ->join('calibration_standard_certificates as cert', 'cert.id', '=', 'u.reference_id')
            ->join('calibration_standards as s', 's.id', '=', 'cert.calibration_standard_id')->where('s.lab_id', $entry->lab_id)
            ->leftJoin('users as operator', 'operator.id', '=', 'u.created_by_id')->orderBy('u.id')
            ->get(['u.id', 'u.reference_id', 'u.used_on', 'u.purpose', 's.id as standard_id', 's.code', 'cert.number', 'operator.name as operator']);
        $issues = self::linked()->where('trace.lab_id', $entry->lab_id)->where('ti.sample_entry_id', $entry->id)
            ->join('calibration_standard_certificates as cert', 'cert.id', '=', 'trace.reference_id')
            ->join('calibration_standards as s', 's.id', '=', 'cert.calibration_standard_id')->where('s.lab_id', $entry->lab_id)
            ->orderBy('trace.id')->selectRaw('jsonb_array_length(trace.events) as event_count')
            ->addSelect(['trace.id', 'trace.reference_id', 'trace.non_conformity_id', 'trace.verified_at', 'tn.verified_at as case_verified_at',
                'trace.state', 'trace.disposition', 's.id as standard_id', 's.code', 'cert.number'])->get();

        return $uses->concat($issues);
    }

    public static function pending(object $row): bool
    {
        return isset($row->state) && (! $row->verified_at || ($row->non_conformity_id && ! $row->case_verified_at));
    }

    /** @return list<mixed> */
    public static function signature(object $row): array
    {
        return isset($row->state)
            ? ['trace', $row->id, $row->reference_id, $row->event_count, $row->verified_at, $row->non_conformity_id, $row->case_verified_at]
            : ['reference', $row->id, $row->reference_id, $row->used_on, $row->purpose];
    }

    /** @param Collection<int,object> $rows
     * @return list<array<string,mixed>> */
    public static function cards(Collection $rows): array
    {
        return $rows->map(fn (object $row): array => [
            'id' => $row->id, 'code' => $row->code, 'number' => $row->number,
            'used_on' => $row->used_on ?? null, 'purpose' => $row->purpose ?? null, 'operator' => $row->operator ?? null,
            'issue' => isset($row->state) ? 'RT-'.$row->id : null, 'pending' => self::pending($row),
            'label' => ! isset($row->state) ? 'Referência utilizada' : ($row->verified_at && self::pending($row)
                ? 'Eficácia por verificar' : CalibrationTraceIssue::STATES[$row->state]),
            'url' => route('calibration.standards.show', ['standard' => $row->standard_id, 'certificate' => $row->reference_id]),
        ])->all();
    }

    private static function cases(int $lab, int $case): Builder
    {
        return CalibrationTraceIssue::where('lab_id', $lab)->where('non_conformity_id', $case);
    }

    public static function hasCase(int $lab, int $case): bool
    {
        return self::cases($lab, $case)->exists();
    }

    public static function ensureVerified(int $lab, int $case): void
    {
        if (self::cases($lab, $case)->whereNull('verified_at')->exists()) {
            throw ValidationException::withMessages(['transition' => 'Conclua a verificação de rastreabilidade antes de confirmar a eficácia.']);
        }
    }

    public static function flagAgain(int $lab, int $case, User $actor): void
    {
        foreach (self::cases($lab, $case)->get() as $issue) {
            ReagentTraceability::flagIssue($issue, $actor);
        }
        self::recheck($lab, self::linked()->where('trace.lab_id', $lab)->where('trace.non_conformity_id', $case)->pluck('ti.sample_entry_id')->all());
    }

    /** @return array<string,mixed>|null */
    public static function forCase(User $actor, VAPNonConformity $case): ?array
    {
        $issues = self::cases($case->lab_id, $case->id)->with('certificate.standard')->latest('id')->get();
        if ($issues->isEmpty()) {
            return null;
        }

        return [
            'blocked' => $issues->whereNull('verified_at')->isNotEmpty(),
            'items' => $actor->can('view_calibrations') ? $issues->filter(fn (CalibrationTraceIssue $issue): bool => $issue->certificate->lab_id === $issue->lab_id)
                ->map(fn (CalibrationTraceIssue $issue): array => [
                    'id' => $issue->id, 'issue' => $issue->reference(), 'pending' => ! $issue->verified_at,
                    'code' => $issue->certificate->standard->code, 'number' => $issue->certificate->number,
                    'label' => CalibrationTraceIssue::STATES[$issue->state], 'url' => CalibrationTraceUsage::url($issue->certificate),
                ])->values()->all() : [],
        ];
    }
}
