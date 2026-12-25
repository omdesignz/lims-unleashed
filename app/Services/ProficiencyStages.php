<?php

namespace App\Services;

use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\User;
use App\Support\ProficiencyPerformance;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The one gate every change of stage goes through, and what each stage leaves behind. */
final class ProficiencyStages
{
    public const CONDITIONS = ['good' => 'Em boas condições', 'restricted' => 'Com reservas', 'rejected' => 'Imprópria para ensaio'];

    public function __construct(private readonly NonConformityEvidence $files) {}

    private static function position(string $status): int
    {
        return (int) array_search($status, array_keys(ProficiencyTest::STAGES), true);
    }

    /** @return array<string, string>|null Why the round, as it now stands, cannot move from the stage it was in. */
    public static function issue(ProficiencyTest $round, string $from, ?string $reason = null): ?array
    {
        $to = $round->status;
        if (self::position($to) < self::position($from)) {
            return blank($reason) ? ['reason' => 'Diga porque é que a ronda volta atrás.'] : null;
        }

        return match (true) {
            $to === $from => null,
            self::position($from) < self::position('completed') && self::position($to) >= self::position('completed')
                && ($missing = self::missingResults($round)) !== [] => ['participant_results' => 'Falta o nosso resultado em: '.implode(', ', $missing).'.'],
            in_array($to, ['reviewed', 'closed'], true) && in_array($round->outcome, [null, 'pending'], true) => ['outcome' => 'Indique o resultado global antes de dar a ronda como avaliada.'],
            $to === 'closed' => ProficiencyFollowUp::closingIssue($round),
            default => null,
        };
    }

    /** @return list<string> Parameters of the round this laboratory has not reported. */
    private static function missingResults(ProficiencyTest $round): array
    {
        if ($round->ownParticipant() === null) {
            return [];
        }
        $reported = collect($round->ownResults())->filter(fn (array $cell): bool => $cell['reported'] !== null || $cell['score'] !== null)->pluck('name_key');

        return collect($round->parameters ?? [])->map(fn (array $row): string => (string) (($row['name'] ?? null) ?: ($row['code'] ?? '')))
            ->reject(fn (string $name): bool => $reported->contains(ProficiencyPerformance::nameKey($name)))->values()->all();
    }

    /**
     * Keeps what was handed in as it was handed in: after submission the values
     * reported stay, a closed round stays, and so does a parameter under follow-up.
     *
     * @param  Collection<string, array<string, mixed>>  $before  this laboratory's results before the change, by parameter
     */
    public static function protect(ProficiencyTest $round, string $from, Collection $before): void
    {
        if ($from === 'closed') {
            throw ValidationException::withMessages(['status' => 'A ronda está fechada. Reabra-a, com o motivo, antes de a alterar.']);
        }
        $after = self::reported($round);
        $changed = in_array($from, ['completed', 'reviewed'], true) ? $before->filter(fn (array $cell, string $key): bool => $cell['reported'] !== null
            && ($after->get($key)['reported'] ?? null) !== $cell['reported'] && ! self::sameFigure($cell['reported'], $after->get($key)['reported'] ?? null)
            || $cell['uncertainty'] !== null && ($after->get($key)['uncertainty'] ?? null) !== $cell['uncertainty']) : collect();
        if ($changed->isNotEmpty()) {
            throw ValidationException::withMessages(['participant_results' => 'O valor já entregue não se altera: '.$changed->pluck('name')->implode(', ').'. Volte a ronda a «Em curso», com o motivo, para o corrigir.']);
        }
        $names = collect($round->parameters ?? [])->map(fn (array $row): string => ProficiencyPerformance::nameKey(($row['name'] ?? null) ?: ($row['code'] ?? '')));
        $lost = $round->findings->reject(fn (ProficiencyFinding $finding): bool => $finding->name_key === ProficiencyFinding::ROUND || $names->contains($finding->name_key));
        if ($lost->isNotEmpty()) {
            throw ValidationException::withMessages(['parameters' => 'Este parâmetro tem seguimento e fica na ronda: '.$lost->pluck('name')->implode(', ').'.']);
        }
    }

    private static function sameFigure(string $before, ?string $after): bool
    {
        [$first, $second] = [str_replace(',', '.', $before), str_replace(',', '.', (string) $after)];

        return is_numeric($first) && is_numeric($second) && (float) $first === (float) $second;
    }

    /** @return Collection<string, array<string, mixed>> */
    public static function reported(ProficiencyTest $round): Collection
    {
        return collect($round->ownResults())->keyBy('name_key');
    }

    /** @param array{on?: ?string, note?: ?string, condition?: ?string, reason?: ?string, attachment_files?: list<UploadedFile>} $context */
    public function record(ProficiencyTest $round, User $actor, ?string $from, array $context = []): void
    {
        $round->milestones = [...($round->milestones ?? []), [
            'status' => $round->status, 'from' => $from, 'on' => $context['on'] ?? today()->toDateString(),
            'note' => $context['note'] ?? null, 'condition' => $context['condition'] ?? null, 'reason' => $context['reason'] ?? null,
            'by' => $actor->name, 'actor_id' => $actor->id, 'at' => now()->toIso8601String(),
            'files' => $this->files->add($round, $context['attachment_files'] ?? []),
        ]];
        $round->closed_at = $round->isClosed() ? ($round->closed_at ?? now()) : null;
    }
}
