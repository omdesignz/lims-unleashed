<?php

namespace App\Support;

use App\Models\QualityCertificate;
use App\Settings\GeneralSettings;
use Illuminate\Support\Collection;

/**
 * What a test report must carry under ISO/IEC 17025:2017 clause 7.8, checked against the very
 * content the report prints. "missing" is something the clause asks of every report; "advice" is
 * something it asks when it applies, which only the laboratory can tell. It never blocks the
 * release: the validator reads it before signing.
 */
final class ReportCompleteness
{
    public const OK = 'ok';

    public const MISSING = 'missing';

    public const ADVICE = 'advice';

    public function __construct(private readonly TestReportContent $content, private readonly GeneralSettings $settings) {}

    /**
     * Each requirement with where it is put right: the sample, the results or the settings.
     *
     * @return list<array{clause: string, label: string, state: string, detail: ?string, place: ?string}>
     */
    public function check(QualityCertificate $certificate): array
    {
        $report = $this->content->report($certificate);
        $results = collect($report['results']);
        $customer = $this->filled($report['customer']);
        $item = $this->filled($report['item']);
        $sampling = $this->filled($report['sampling']['rows']);
        $dates = $this->filled($report['dates']);
        $address = ControlledDocument::laboratoryAddress($this->settings);

        return array_values(array_filter([
            $this->item('7.8.2.1 b)', 'Nome e morada do laboratório', filled($address), 'Falta a morada nas definições do laboratório.', 'settings'),
            $this->item('7.8.2.1 e)', 'Cliente e contacto', isset($customer['Cliente']) && (isset($customer['Morada']) || isset($customer['Contacto'])), isset($customer['Cliente']) ? 'Falta a morada ou um contacto do cliente.' : 'Falta o nome do cliente.', 'customer'),
            $this->item('7.8.2.1 f)', 'Método de cada ensaio', $results->isNotEmpty() && $results->every(fn (array $result): bool => filled($result['method'])), $results->isEmpty() ? 'O relatório não tem resultados.' : $this->named('Sem método', $results, fn (array $result): bool => blank($result['method'])), 'results'),
            $this->item('7.8.2.1 g)', 'Identificação do item', isset($item['Designação'], $item['Código laboratorial']), 'Falta a designação do item ou o código laboratorial.', 'sample'),
            $this->item('7.8.2.1 g)', 'Estado do item à recepção', isset($item['Estado à recepção']), 'Não há registo do estado em que a amostra chegou.', 'sample', self::ADVICE),
            $this->item('7.8.2.1 h)', 'Data de recepção', isset($dates['Recepção da amostra']), 'Falta a data de recepção da amostra.', 'sample'),
            $this->item('7.8.2.1 i)', 'Datas dos ensaios', isset($dates['Início dos ensaios'], $dates['Fim dos ensaios']), 'Faltam as datas de início ou de fim dos ensaios.', 'sample'),
            $this->sampling($report['sampling']['by_laboratory'], $sampling),
            $this->item('7.8.2.1 m)', 'Resultados com unidade', $results->isNotEmpty() && $results->every(fn (array $result): bool => filled($result['value']) && (filled($result['unit']) || ! $this->numeric($result['value']))), $results->isEmpty() ? 'O relatório não tem resultados.' : $this->named('Sem valor ou sem unidade', $results, fn (array $result): bool => blank($result['value']) || (blank($result['unit']) && $this->numeric($result['value']))), 'results'),
            $this->uncertainty($results),
            $this->conformity($results, ReportDecisionRule::resolve($report['decision_rule'])),
            $this->item('7.8.2.1 o)', 'Quem autoriza o relatório', $report['authorised'], 'Fica preenchido com a assinatura do validador.', null, self::ADVICE),
        ]));
    }

    /**
     * @param  array<string, string>  $rows
     * @return array<string, mixed>
     */
    private function sampling(?bool $byLaboratory, array $rows): array
    {
        if ($byLaboratory !== true) {
            return $this->item('7.8.2.1 k)', 'Amostragem', $byLaboratory === false, 'Não está registado quem fez a colheita.', 'sample', self::ADVICE);
        }
        $absent = array_diff(['Data de colheita', 'Local de colheita', 'Plano de amostragem'], array_keys($rows));

        return $this->item('7.8.5', 'Amostragem pelo laboratório', $absent === [], 'Falta: '.mb_strtolower(implode(', ', $absent)).'.', 'sample');
    }

    /**
     * Uncertainty is owed when it affects conformity to a limit (7.8.3.1 c).
     *
     * @param  Collection<int, array<string, mixed>>  $results
     * @return array<string, mixed>|null
     */
    private function uncertainty(Collection $results): ?array
    {
        $limited = $results->filter(fn (array $result): bool => $this->limited($result) && $this->numeric($result['value']));
        $without = fn (array $result): bool => blank($result['uncertainty']);
        $factorless = fn (array $result): bool => filled($result['uncertainty']) && blank($result['coverage_factor']);
        if ($limited->isEmpty() && ! $results->contains($factorless)) {
            return null;
        }

        return $limited->contains($without)
            ? $this->item('7.8.3.1 c)', 'Incerteza de medição', false, $this->named('Com limite e sem incerteza', $limited, $without), 'results', self::ADVICE)
            : $this->item('7.8.3.1 c)', 'Incerteza de medição', ! $results->contains($factorless), $this->named('Incerteza sem factor de expansão', $results, $factorless), 'results', self::ADVICE);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $results
     * @return array<string, mixed>|null
     */
    private function conformity(Collection $results, string $rule): ?array
    {
        $limited = $results->filter(fn (array $result): bool => $this->limited($result));
        if ($limited->isEmpty() || $rule === ReportDecisionRule::RESULTS_ONLY) {
            return null;
        }
        if ($rule === ReportDecisionRule::UNSUPPORTED) {
            return $this->item('7.8.6', 'Declaração de conformidade', false, 'A regra de decisão registada não é conhecida. A direcção técnica tem de a confirmar.', 'sample');
        }
        $unsourced = fn (array $result): bool => blank($result['origin']);
        $unassessed = fn (array $result): bool => ReportDecisionRule::assess($result, $rule) === null;

        return $limited->contains($unassessed)
            ? $this->item('7.8.6', 'Declaração de conformidade', false, $this->named('Sem apreciação possível', $limited, $unassessed), 'results', self::ADVICE)
            : $this->item('7.8.6.2 b)', 'Declaração de conformidade', ! $limited->contains($unsourced), $this->named('Limite sem a norma ou especificação de origem', $limited, $unsourced), 'results', self::ADVICE);
    }

    /** @return array{clause: string, label: string, state: string, detail: ?string, place: ?string} */
    private function item(string $clause, string $label, bool $present, ?string $detail, ?string $place, string $otherwise = self::MISSING): array
    {
        return ['clause' => $clause, 'label' => $label, 'state' => $present ? self::OK : $otherwise, 'detail' => $present ? null : $detail, 'place' => $present ? null : $place];
    }

    /**
     * @param  array<int, array{label: string, value: mixed}>  $rows
     * @return array<string, string>
     */
    private function filled(array $rows): array
    {
        return collect($rows)->filter(fn (array $row): bool => filled($row['value']))->pluck('value', 'label')->all();
    }

    /** @param  Collection<int, array<string, mixed>>  $results */
    private function named(string $problem, Collection $results, callable $which): string
    {
        $names = $results->filter($which)->pluck('parameter')->unique()->values();

        return $problem.': '.$names->take(4)->implode(', ').($names->count() > 4 ? ' e mais '.($names->count() - 4) : '').'.';
    }

    /** @param  array<string, mixed>  $result */
    private function limited(array $result): bool
    {
        return filled($result['minimum']) || filled($result['maximum']);
    }

    private function numeric(mixed $value): bool
    {
        return preg_match('/^[<>≤≥]?\s*[-+]?\d/u', trim((string) $value)) === 1;
    }
}
