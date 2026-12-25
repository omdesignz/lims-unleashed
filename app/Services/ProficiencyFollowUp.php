<?php

namespace App\Services;

use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Support\ProficiencyPerformance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a round still asks of the laboratory. A result that did not go well is
 * due from the moment it is scored; the finding keeps what was done about it.
 */
final class ProficiencyFollowUp
{
    public const FAILED = ['questionable', 'unsatisfactory'];

    private const STEPS = [
        'open' => ['assess', 'link', 'impact', 'exclude'],
        'investigating' => ['investigate', 'assign', 'link', 'impact', 'exclude'],
        'verification' => ['verify', 'return', 'assign', 'link', 'impact', 'exclude'],
        'verified' => ['reopen'],
    ];

    public function __construct(private readonly ProficiencyPerformance $performance) {}

    /** @return array<string, array<string, mixed>> This laboratory's failing results, by parameter. */
    public static function failing(ProficiencyTest $round): array
    {
        $rows = collect($round->ownResults())->filter(fn (array $cell): bool => $cell['name_key'] !== '' && in_array($cell['outcome'], self::FAILED, true))
            ->sortBy(fn (array $cell): int => $cell['outcome'] === 'unsatisfactory' ? 0 : 1)->unique('name_key')->keyBy('name_key')->all();

        if ($rows === [] && ! $round->isOrganizer() && in_array($round->outcome, self::FAILED, true)) {
            $rows[ProficiencyFinding::ROUND] = [
                'name' => 'Resultado global', 'name_key' => ProficiencyFinding::ROUND, 'unit' => null, 'value' => null, 'assigned_value' => null,
                'score' => $round->z_score === null ? null : (float) $round->z_score, 'outcome' => $round->outcome,
            ];
        }

        return $rows;
    }

    /**
     * The failing results and whatever already has follow-up, each with where it stands.
     *
     * @return Collection<string, array{key: string, name: string, cell: ?array<string, mixed>, finding: ?ProficiencyFinding, state: string, label: string, settled: bool}>
     */
    public static function rows(ProficiencyTest $round): Collection
    {
        $failing = self::failing($round);
        $findings = $round->findings->keyBy('name_key');
        $own = collect($round->ownResults())->keyBy('name_key');

        return collect($failing)->keys()->merge($findings->keys())->unique()->mapWithKeys(function (string $key) use ($round, $failing, $findings, $own): array {
            $finding = $findings->get($key);
            $cell = $failing[$key] ?? $own->get($key);
            $state = self::state($round, $finding, $failing[$key] ?? null, $cell, $failing !== []);

            return [$key => [
                'key' => $key, 'name' => $cell['name'] ?? $finding->name, 'cell' => $cell, 'finding' => $finding, 'state' => $state,
                'label' => ProficiencyFinding::STATES[$state] ?? ['case' => 'Em tratamento na não conformidade', 'treated' => 'Eficácia confirmada na não conformidade',
                    'corrected' => 'Resultado corrigido', 'escalate' => 'Exige não conformidade'][$state],
                'settled' => in_array($state, ['verified', 'treated', 'corrected'], true),
            ]];
        });
    }

    /**
     * @param  array<string, mixed>|null  $failure
     * @param  array<string, mixed>|null  $cell
     */
    private static function state(ProficiencyTest $round, ?ProficiencyFinding $finding, ?array $failure, ?array $cell, bool $othersFail): string
    {
        if ($finding === null) {
            return 'open';
        }
        if ($finding->non_conformity_id) {
            return $finding->isSettled() ? 'treated' : 'case';
        }
        if ($finding->verified_at) {
            return ($failure['outcome'] ?? null) === 'unsatisfactory' ? 'escalate' : 'verified';
        }
        $corrected = $finding->name_key === ProficiencyFinding::ROUND
            ? $failure === null && ($round->outcome === 'satisfactory' || $othersFail)
            : $failure === null && ($cell['outcome'] ?? null) === 'satisfactory';

        return $corrected && ! DB::table('proficiency_impacts')->where('finding_id', $finding->id)->whereNull('excluded_at')->exists()
            ? 'corrected' : $finding->state;
    }

    /** @return Collection<string, array<string, mixed>> */
    public static function pending(ProficiencyTest $round): Collection
    {
        // Rounds closed before the follow-up existed were settled with the text written then.
        return self::rows($round)->reject(fn (array $row): bool => $row['settled'] || ($round->isClosed() && $row['finding'] === null));
    }

    /** @return array<string, string>|null Why the round cannot be closed yet. */
    public static function closingIssue(ProficiencyTest $round): ?array
    {
        $pending = self::rows($round)->where('settled', false);

        return match (true) {
            $pending->isNotEmpty() => ['findings' => 'Conclua o seguimento antes de fechar a ronda: '.$pending->pluck('name')->implode(', ').'.'],
            self::needsAccount($round) => ['corrective_actions' => ProficiencyTest::ACTION_NEEDED],
            default => null,
        };
    }

    /** Whoever organises a round has no result of its own to follow up, and writes what was done. */
    private static function needsAccount(ProficiencyTest $round): bool
    {
        return $round->isOrganizer() && in_array($round->outcome, self::FAILED, true) && self::rows($round)->isEmpty() && blank($round->corrective_actions);
    }

    public static function isPending(ProficiencyTest $round): bool
    {
        return self::pending($round)->isNotEmpty() || (! $round->isClosed() && self::needsAccount($round));
    }

    /** What was done about the results of the round, in one line for a report. */
    public static function summary(ProficiencyTest $round): ?string
    {
        $rows = self::rows($round)->filter(fn (array $row): bool => $row['finding'] !== null)
            ->map(fn (array $row): string => $row['name'].': '.($row['finding']->nonConformity ? $row['finding']->nonConformity->nc_number.', '.mb_strtolower($row['label']) : ($row['finding']->correction ?: $row['label'])));

        return implode("\n", array_filter([$rows->implode("\n"), $round->corrective_actions])) ?: null;
    }

    /**
     * Parameters whose previous judged result was not satisfactory either: two
     * warnings in a row count as an action signal (ISO 13528, 9.4.2).
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function repeated(ProficiencyTest $round, array $keys): array
    {
        $keys = array_values(array_diff($keys, [ProficiencyFinding::ROUND]));

        return array_keys(array_filter($keys === [] ? [] : $this->performance->judged($round->lab_id, $keys), function (array $results) use ($round): bool {
            $position = array_search($round->id, array_column($results, 'id'), true);

            return $position !== false && $position > 0 && $results[$position - 1]['outcome'] !== 'satisfactory';
        }));
    }

    /** @param array<string, mixed> $row */
    public static function mustEscalate(array $row, bool $repeated): bool
    {
        return in_array($row['cell']['outcome'] ?? null, self::FAILED, true) && ($row['cell']['outcome'] === 'unsatisfactory' || $repeated);
    }

    /**
     * What can be done about a result now. Once it is in a non-conformity, the
     * cause and the actions are worked there and only the lots stay here.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public static function steps(ProficiencyTest $round, array $row, bool $repeated): array
    {
        if ($round->isClosed() || in_array($row['state'], ['treated', 'corrected'], true)) {
            return [];
        }
        if ($row['state'] === 'case') {
            return ['impact', 'exclude'];
        }

        return array_values(array_diff(
            self::STEPS[$row['state'] === 'escalate' ? 'verified' : $row['state']],
            self::mustEscalate($row, $repeated) ? ['investigate', 'verify'] : []
        ));
    }
}
