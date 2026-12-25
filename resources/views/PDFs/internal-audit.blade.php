@php
    use App\Models\AuditCheck;
    use App\Models\InternalAudit;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $closed = $audit->status === InternalAudit::CLOSED;
    $states = [InternalAudit::PLANNED => 'Planeada', InternalAudit::RUNNING => 'A decorrer', InternalAudit::CLOSED => 'Encerrada', InternalAudit::CANCELLED => 'Cancelada'];

    $documentTitle = $closed ? 'Relatório de Auditoria' : 'Plano de Auditoria';
    $documentNumber = $audit->reference();
    $documentRevision = count($previousReports);
    $lastRevision = last($previousReports);
    $issueDate = now()->format('d/m/Y');
    $controlRows = [['N.º', $documentNumber], ['Estado', $states[$audit->status]], ['Emissão', $issueDate]];
    $footerNotice = $audit->title;
    $verification = $documentNumber.' · Rev. '.$documentRevision.' · '.$audit->title.' · '.$issueDate;

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Auditoria', 'value' => $audit->title, 'wide' => true],
        ['label' => 'Tipo', 'value' => InternalAudit::KINDS[$audit->kind]],
        ['label' => 'Critérios', 'value' => $audit->criteria],
        ['label' => 'Datas previstas', 'value' => $audit->planned_from->format('d/m/Y').' a '.$audit->planned_until->format('d/m/Y')],
        ['label' => 'Realizada', 'value' => $audit->started_at ? $audit->started_at->format('d/m/Y').($audit->closed_at ? ' a '.$audit->closed_at->format('d/m/Y') : '') : null],
        ['label' => 'Auditor coordenador', 'value' => $audit->kind === 'external' ? $audit->external_auditor : $audit->leadAuditor?->name],
        ['label' => 'Outros auditores', 'value' => implode(', ', $auditors) ?: null],
        ['label' => 'Área', 'value' => $audit->department?->name],
        ['label' => 'Responde pela área', 'value' => $audit->auditee?->name],
    ]);

    $tally = $audit->checks->whereNotNull('verdict')->countBy('verdict');
    $summary = $tally->isEmpty() ? '' : ControlledDocument::keyValueGrid(collect(AuditCheck::VERDICTS)->map(fn (string $label, string $key): array => ['label' => $label, 'value' => (string) ($tally[$key] ?? 0)])->values()->all());

    $text = fn (?string $value): string => filled($value) ? '<p class="doc-text">'.nl2br(e($value), false).'</p>' : '';
    $files = fn (array $files): string => $files === [] ? '' : $text('Documentos · '.implode(', ', array_column($files, 'name')));
    $summaryText = fn (?string $value): string => e(Str::limit(Str::squish((string) $value), 300, '…'));
    $findings = $audit->checks->whereIn('verdict', AuditCheck::FINDINGS)->sortBy(fn (AuditCheck $check): int => array_search($check->verdict, AuditCheck::FINDINGS, true));
    $findingsHtml = $findings->map(function (AuditCheck $check) use ($rows, $summaryText): string {
        $record = $rows[$check->id]['non_conformity'] ?? null;

        return '<tr><td>'.e($check->reference()).'</td><td>'.e($check->clause ?: '—').'</td><td><strong>'.e(AuditCheck::VERDICTS[$check->verdict]).'</strong></td>'
            .'<td>'.$summaryText($check->evidence).'</td><td>'.e(($record['nc_number'] ?? '—').(! empty($record['suggested']) ? ' (por confirmar)' : '')).'</td></tr>';
    })->implode('');
    $findingsHtml = $findingsHtml === '' ? ($closed ? '<p class="doc-text">Nenhuma constatação.</p>' : '')
        : '<table class="doc-results doc-plain"><thead><tr><th style="width:13%;">Referência</th><th style="width:9%;">Cláusula</th><th style="width:17%;">Constatação</th><th>Evidência</th><th style="width:17%;">Não conformidade</th></tr></thead><tbody>'.$findingsHtml.'</tbody></table>';

    $checklist = $audit->checks->sort(fn (AuditCheck $a, AuditCheck $b): int => version_compare($a->clause ?? '99', $b->clause ?? '99') ?: $a->position <=> $b->position)
        ->map(fn (AuditCheck $check): string => '<tr><td>'.e($check->clause ?: '—').'</td><td>'.$summaryText($check->question).'<br><small>'.e($check->reference()).($check->answered_at ? ' · '.e($check->answeredBy?->name ?? '—').' · '.$check->answered_at->format('d/m/Y H:i') : '').'</small></td><td>'.e(AuditCheck::VERDICTS[$check->verdict] ?? '').'</td><td>'.$summaryText($check->evidence).'</td></tr>')->implode('');
    $checklist = $checklist === '' ? '' : '<table class="doc-results doc-plain"><thead><tr><th style="width:9%;">Cláusula</th><th style="width:41%;">Questão</th><th style="width:15%;">Resposta</th><th>Evidência</th></tr></thead><tbody>'.$checklist.'</tbody></table>';

    $details = $audit->checks->map(function (AuditCheck $check) use ($text, $files): string {
        $question = mb_strwidth($check->question) > 300 ? $text($check->question) : '';
        $evidence = mb_strwidth((string) $check->evidence) > 300 || str_contains((string) $check->evidence, "\n") ? $text($check->evidence) : '';
        $content = $question.$evidence.$files($check->evidence_files ?? []);

        return $content ? '<p class="doc-text" style="page-break-after:avoid;"><strong>'.e($check->reference()).'</strong></p>'.$content : '';
    })->implode('');
    $date = fn (?string $value): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format('d/m/Y') : '—';
    $stages = ['draft' => 'Em preparação', 'planned' => 'Planeada', 'implemented' => 'Executada', 'ineffective' => 'Sem eficácia', 'effective' => 'Eficaz'];
    $followUp = $findings->map(function (AuditCheck $check) use ($rows, $date, $stages, $text, $files): string {
        $row = $rows[$check->id];
        $review = $row['follow_up'];
        $record = $row['non_conformity'];
        $html = ControlledDocument::keyValueGrid([
            ['label' => $check->reference(), 'value' => $review['label'].($review['late'] ? ' · Em atraso' : '')],
            ['label' => $review['done'] ? 'Revista por' : 'Seguimento', 'value' => $review['done']
                ? ($review['completed_by'] ?? '—').' · '.$date($review['completed_at'])
                : ($review['owner'] ?? 'Por atribuir').($review['due_on'] ? ' · '.$date($review['due_on']) : '')],
            ['label' => 'Não conformidade', 'value' => $record ? $record['nc_number'].($record['suggested'] ? ' (por confirmar)' : ($record['total'] ? ' · Eficácia confirmada '.$record['effective'].'/'.$record['total'] : '')) : null, 'wide' => true],
        ]);
        if ($record && ! $record['suggested']) {
            $html .= $text(implode(' · ', array_filter([$record['owner'], $record['verified_at'] ? 'Verificada em '.$date($record['verified_at']) : null,
                $record['closed_at'] ? 'Encerrada em '.$date($record['closed_at']) : ($record['due_on'] ? 'Resolução até '.$date($record['due_on']) : null)])));
            if (! $record['total'] && $record['verification_evidence']) {
                $html .= $text($record['verification_evidence']);
            }
        }
        if ($review['review_outdated']) {
            $html .= $text('O dossier mudou após a revisão. É necessária nova confirmação.');
        }
        foreach ($record['actions'] ?? [] as $action) {
            $html .= $text('Acção #'.$action['id'].' · '.$stages[$action['stage']].' · '.($action['owner'] ?? 'Por atribuir').' · Prazo '.$date($action['due_on'])."\n".$action['corrective_action']);
            if ($action['effectiveness_criterion']) {
                $html .= $text('Critério de eficácia · '.$action['effectiveness_criterion'].' · Revisão até '.$date($action['verification_due_on']));
            }
            if ($action['implementation_evidence']) {
                $html .= $text('Execução · '.$action['implementation_evidence']);
            }
            if ($action['checked_at']) {
                $html .= $text('Verificação · '.$date($action['checked_at']).' · '.$action['checked_by']."\n".$action['evidence']);
            }
        }
        foreach (array_reverse($review['history']) as $event) {
            $html .= $text($date($event['at']).' · '.$event['by'].' · '.$event['label']
                .($event['operation'] === 'plan' ? ' · '.$event['owner'].' · '.$date($event['due_on']) : '')
                .(isset($event['case']) ? ' · '.$event['case']['number'].' (v'.$event['case']['revision'].')' : '')."\n".$event['note']).$files($event['files']);
        }

        return $html;
    })->implode('');
    $closing = ! $closed ? '' : ControlledDocument::keyValueGrid([
        ['label' => 'Encerrada por', 'value' => $audit->closedBy?->name],
        ['label' => 'Encerrada em', 'value' => $audit->closed_at?->format('d/m/Y H:i')],
    ]);
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identification],
        ['Objectivos', $text($audit->objectives)],
        ['Âmbito', $text($audit->scope)],
        ['Programa de trabalho', $text($audit->agenda)],
        ['Revisão do relatório', $lastRevision ? $text($lastRevision['decision']."\n".$lastRevision['reopened_by'].' · '.$date($lastRevision['reopened_at'])) : ''],
        [$closed ? 'Conclusão' : 'Conclusão em revisão', $text($audit->conclusion)],
        ['Resumo', $summary],
        ['Constatações', $findingsHtml],
        ['Pontos fortes', $text($audit->strengths)],
        ['Lista de verificação', $checklist],
        ['Registos e documentos da lista', $details, mb_strlen($details) < 1200],
        ['Encerramento', $closing],
        ['Seguimento em '.$issueDate, $followUp],
    ]) !!}
    {!! ControlledDocument::endMark($closed ? 'relatório' : 'plano') !!}
@endsection
