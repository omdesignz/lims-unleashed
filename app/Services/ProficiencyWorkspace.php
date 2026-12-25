<?php

namespace App\Services;

use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Support\ProficiencyPerformance;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/** The follow-up of a round as one person may see it. */
final class ProficiencyWorkspace
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly ProficiencyFollowUp $followUp,
        private readonly ProficiencyImpacts $impacts,
        private readonly ProficiencyControl $control,
        private readonly ProficiencyPerformance $performance,
    ) {}

    /** @return array<string, mixed> */
    public function detail(User $viewer, ProficiencyTest $round): array
    {
        $round->load(['findings.nonConformity', 'findings.owner:id,name']);
        abort_if($round->findings->contains(fn (ProficiencyFinding $finding): bool => $finding->lab_id !== $round->lab_id
            || ($finding->nonConformity && (int) $finding->nonConformity->lab_id !== $round->lab_id)), 404);

        $rows = ProficiencyFollowUp::rows($round);
        $keys = $rows->keys()->reject(fn (string $key): bool => $key === ProficiencyFinding::ROUND)->values()->all();
        $repeated = $this->followUp->repeated($round, $keys);
        $judged = $keys === [] ? [] : $this->performance->judged($round->lab_id, $keys);
        $charts = $this->control->around($viewer, $round, $keys);
        $sign = ! session()->has('impersonate');
        $manage = $sign && $viewer->can('edit_proficiency_tests');
        $sees = ['lots' => $viewer->can('view_samples'), 'cases' => $viewer->can('view_occurrences')];

        return [
            'revision' => $round->workRevision(),
            'closing' => $round->isClosed() ? null : Arr::first(ProficiencyFollowUp::closingIssue($round) ?? []),
            'pending' => ProficiencyFollowUp::pending($round)->count(),
            'uncased' => $round->isClosed() ? 0 : ProficiencyFollowUp::pending($round)->filter(fn (array $row): bool => ! $row['finding']?->non_conformity_id)->count(),
            'rows' => $rows->map(fn (array $row): array => $this->row($viewer, $round, $row, in_array($row['key'], $repeated, true), $judged[$row['key']] ?? [], $charts[$row['key']] ?? [], $sees))->values()->all(),
            'team' => $manage ? $this->ownership->eligibleUsers($round->lab_id)->orderBy('name')->get(['id', 'name'])->toArray() : [],
            'contextLabId' => $round->lab_id,
            'minimumPoints' => ProficiencyControl::MINIMUM_POINTS,
            'can' => [
                'manage' => $manage,
                'lots' => $manage && $sees['lots'] && $viewer->can('edit_samples'),
                'link' => $manage && $sees['cases'] && $viewer->can('edit_occurrences'),
                'report' => $sign && $sees['cases'] && $viewer->can('add_occurrences'),
                'sample' => $manage && $sees['lots'],
                'results' => $viewer->can('view_results'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $judged
     * @param  list<array<string, mixed>>  $charts
     * @param  array{lots: bool, cases: bool}  $sees
     * @return array<string, mixed>
     */
    private function row(User $viewer, ProficiencyTest $round, array $row, bool $repeated, array $judged, array $charts, array $sees): array
    {
        $finding = $row['finding'];
        $case = $finding?->nonConformity;
        $global = $row['key'] === ProficiencyFinding::ROUND;

        return [
            ...Arr::only($row, ['key', 'name', 'state', 'label', 'settled']),
            ...Arr::only($row['cell'] ?? ['outcome' => null], ['score', 'outcome', 'value', 'unit', 'assigned_value']),
            ...($finding?->only(['id', 'owner_id', 'impact', 'cause', 'correction', 'rationale', 'verification']) ?? ['id' => null]),
            'due_on' => $finding?->due_on?->toDateString(), 'corrected_on' => $finding?->corrected_on?->toDateString(), 'verified_at' => $finding?->verified_at?->toIso8601String(),
            'owner' => $finding?->owner?->name,
            'overdue' => ! $row['settled'] && ! $case && $finding?->due_on?->isBefore(today()),
            'repeated' => $repeated, 'must_escalate' => ProficiencyFollowUp::mustEscalate($row, $repeated),
            'steps' => ProficiencyFollowUp::steps($round, $row, $repeated),
            'has_case' => $case !== null,
            'case' => $case && $sees['cases'] ? [...QualityControlDeviations::card($case), 'title' => $case->title] : null,
            'lots' => $finding && $sees['lots'] ? $this->impacts->linkedLots($finding) : [],
            'charts' => $charts,
            'exposure' => $global ? null : $this->control->exposure($viewer, $round, $row['name'], $judged, $finding?->corrected_on),
            'laterRounds' => $finding?->corrected_on ? collect($judged)->filter(fn (array $other): bool => $other['id'] !== $round->id && $other['outcome'] === 'satisfactory'
                && $other['date'] >= $finding->corrected_on->toDateString())->map(fn (array $other): array => Arr::only($other, ['id', 'reference', 'date', 'score']))->values()->all() : [],
            'events' => $this->events($finding, $sees),
        ];
    }

    /**
     * @param  array{lots: bool, cases: bool}  $sees
     * @return Collection<int, array<string, mixed>>
     */
    private function events(?ProficiencyFinding $finding, array $sees): Collection
    {
        return collect($finding?->events)->reverse()->values()->map(function (array $event) use ($sees): array {
            $visible = match ($event['operation']) {
                'impact', 'exclude' => $sees['lots'],
                'link' => $sees['cases'],
                default => true,
            };

            return [
                'operation' => $event['operation'], 'title' => ProficiencyFinding::EVENTS[$event['operation']], 'at' => $event['at'], 'by' => $event['by'],
                'details' => $visible ? Arr::except($event['details'], $sees['lots'] ? [] : ['lot_count']) : [],
                'files' => $visible ? array_map(fn (array $file): array => Arr::only($file, ['id', 'name', 'size']), $event['files']) : [],
            ];
        });
    }

    /** @return Collection<int, array<string, mixed>> The files of the follow-up this person may open. */
    public function files(User $viewer, ProficiencyFinding $finding): Collection
    {
        $visible = $this->events($finding, ['lots' => $viewer->can('view_samples'), 'cases' => $viewer->can('view_occurrences')])->pluck('files')->collapse()->pluck('id');

        return collect($finding->events)->pluck('files')->collapse()->whereIn('id', $visible)->values();
    }

    /** @return list<array<string, mixed>> The stages the round went through, newest first. */
    public static function milestones(ProficiencyTest $round): array
    {
        return collect($round->milestones)->reverse()->map(fn (array $step): array => [
            ...Arr::except($step, ['actor_id', 'files']),
            'label' => ProficiencyTest::STAGES[$step['status']] ?? $step['status'],
            'condition' => ProficiencyStages::CONDITIONS[$step['condition']] ?? null,
            'files' => array_map(fn (array $file): array => Arr::only($file, ['id', 'name', 'size']), $step['files']),
        ])->values()->all();
    }
}
