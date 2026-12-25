<?php

namespace App\Support;

use App\Models\VAPNonConformity;
use App\Models\VAPNonConformityAction;
use App\Services\AuditFindings;
use Carbon\CarbonImmutable;

class NonConformityLifecycleReport
{
    public static function actionStage(VAPNonConformityAction $action): string
    {
        return match ($action->workStage()) {
            'withdrawn' => 'Retirada',
            'ineffective' => 'Ineficaz',
            'effective' => 'Eficaz',
            'implemented' => 'Executada',
            'planned' => 'Por executar',
            default => 'Plano incompleto',
        };
    }

    /** @return array<int, array{0: string, 1: ?string}> */
    public static function investigation(VAPNonConformity $record): array
    {
        $reader = auth()->user();
        $findings = $reader ? app(AuditFindings::class)->forCase($record, $reader) : [];
        $snapshot = $record->qc_source_snapshot;
        $canView = $record->linkedToQualityControl() && auth()->user()?->can($record->control_chart_point_id ? 'view_control_charts' : 'view_samples');

        return [
            ...($canView && $snapshot ? [['Origem no CQ interno', collect(['label', 'name', 'lot', 'date', 'value', 'state'])->map(fn (string $key): ?string => $snapshot[$key] ?? null)->filter(fn ($value): bool => filled($value))->join(' · ')]] : []),
            ...($canView && filled($snapshot['response'] ?? null) ? [
                [$record->control_chart_point_id ? 'Resposta na carta à abertura' : 'Notas da decisão à abertura', $snapshot['response']],
            ] : []),
            ...array_map(fn (array $finding): array => [
                'Auditoria · '.$finding['reference'],
                implode(' · ', array_filter([$finding['audit'], $finding['clause'] ? 'Cláusula '.$finding['clause'] : null, $finding['follow_up']['label']])),
            ], $findings),
            ['Contenção imediata', $record->containment],
            ['Avaliação do impacto', $record->impact_assessment],
        ];
    }

    /** @param array<string,mixed> $entry */
    public static function reviewContext(array $entry): ?string
    {
        $source = $entry['source_at_review'] ?? null;
        if (! $source) {
            return null;
        }
        $lines = [];
        if (($source['kind'] ?? null) === 'control_point' && auth()->user()?->can('view_control_charts')) {
            if ($source['excluded'] ?? false) {
                $lines[] = 'O ponto estava excluído da carta.';
            }
            $lines[] = $source['source_issue'] ?? null;
            array_push($lines, ...($source['changes'] ?? []));
            if ($follow = $source['follow_up'] ?? null) {
                $lines[] = 'Seguimento na verificação · '.$follow['count'].($follow['count'] === 1 ? ' leitura' : ' leituras').' · '.$follow['attention'].' a rever';
                foreach ($follow['readings'] as $reading) {
                    $state = $reading['source_issue'] ?: ($reading['historical_signal'] ? 'Sinal anterior' : $reading['state_label']);
                    $lines[] = '#'.$reading['sequence'].' · '.$reading['measured_at'].' · '
                        .trim(ControlChartDocument::number($reading['value']).' '.$follow['unit']).' · '.$state;
                }
                if ($follow['count'] > count($follow['readings'])) {
                    $lines[] = 'Amostra de '.count($follow['readings']).' leituras apresentada na avaliação, com prioridade aos avisos.';
                }
            }
        }
        if (isset($source['current']) && auth()->user()?->can('view_samples')) {
            $lot = $source['current'];
            $lines[] = 'Lote na verificação · '.$lot['approved'].' de '.$lot['results'].' resultados aprovados · '.$lot['missing'].' em falta · '.$lot['counters'].' contra-análises';
        } elseif (($source['kind'] ?? null) === 'internal_qc' && auth()->user()?->can('view_samples')) {
            $lines[] = $source['source_issue'] ?? null;
        }

        return collect($lines)->filter()->join("\n") ?: null;
    }

    /** @return array<int, array{0: string, 1: string}> */
    public static function summary(VAPNonConformity $record): array
    {
        return array_map(fn (array $row): array => [$row[0], $row[1] ?? 'Não registada'], [
            ['Revisão do fluxo', (string) $record->workflow_revision],
            ['Resolvida em', $record->resolved_at?->format('d/m/Y H:i:s')],
            ['Evidência de resolução', $record->resolution_evidence],
            ['Verificada em', $record->verified_at?->format('d/m/Y H:i:s')],
            ['Evidência de verificação', $record->verification_evidence],
            ['Encerrada em', $record->closed_at?->format('d/m/Y H:i:s')],
        ]);
    }

    /** @return array<int, array{revision: string, action: string, from: string, to: string, actor: string, at: string, evidence: string}> */
    public static function history(VAPNonConformity $record): array
    {
        $actions = ['resolve' => 'Resolução', 'verify' => 'Verificação', 'close' => 'Encerramento', 'reopen' => 'Reabertura',
            'link' => 'Ligação ao CQ interno', 'investigate' => 'Investigação', 'plan' => 'Plano', 'implement' => 'Execução', 'withdraw' => 'Retirada',
            'triage' => 'Atribuição', 'edited' => 'Edição', 'verification_invalidated' => 'Verificação invalidada'];
        $states = ['opened' => 'Aberta', 'in_progress' => 'Em curso', 'resolved' => 'Resolvida', 'closed' => 'Fechada'];

        return collect($record->workflow_history ?? [])->sortBy('revision')->map(fn (array $entry): array => [
            'revision' => (string) $entry['revision'],
            'action' => (($entry['outcome'] ?? null) === 'ineffective' ? 'Verificação · Ineficaz' : ($actions[$entry['action']] ?? $entry['action']))
                .(isset($entry['action_id']) ? ' #'.$entry['action_id'] : ''),
            'from' => $states[$entry['from']] ?? $entry['from'],
            'to' => $states[$entry['to']] ?? $entry['to'],
            'actor' => $entry['actor_name'],
            'at' => CarbonImmutable::parse($entry['at'])->setTimezone(config('app.timezone'))->format('d/m/Y H:i:s'),
            'evidence' => collect([
                $entry['evidence'],
                ...array_map(fn (array $check): string => 'Critério #'.$check['action_id'].' · '.$check['criterion'], $entry['checks'] ?? []),
                self::reviewContext($entry),
                ! empty($entry['attachment_ids']) ? 'Anexos do dossier · #'.implode(', #', $entry['attachment_ids']) : null,
            ])->filter(fn ($value): bool => filled($value))->join("\n"),
        ])->values()->all();
    }
}
