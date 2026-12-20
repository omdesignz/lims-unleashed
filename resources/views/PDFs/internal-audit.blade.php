@php
    use App\Models\AuditCheck;
    use App\Models\InternalAudit;
    use App\Support\ControlledDocument;

    $closed = $audit->status === InternalAudit::CLOSED;
    $states = [InternalAudit::PLANNED => 'Planeada', InternalAudit::RUNNING => 'A decorrer', InternalAudit::CLOSED => 'Encerrada', InternalAudit::CANCELLED => 'Cancelada'];

    $documentTitle = $closed ? 'Relatório de Auditoria' : 'Plano de Auditoria';
    $documentNumber = $audit->reference();
    $issueDate = now()->format('d/m/Y');
    $controlRows = [['N.º', $documentNumber], ['Estado', $states[$audit->status]], ['Emissão', $issueDate]];
    $footerNotice = $audit->title;
    $verification = $documentNumber.' · '.$audit->title.' · '.$issueDate;

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Auditoria', 'value' => $audit->title, 'wide' => true],
        ['label' => 'Tipo', 'value' => InternalAudit::KINDS[$audit->kind]],
        ['label' => 'Critérios', 'value' => $audit->criteria],
        ['label' => 'Datas previstas', 'value' => $audit->planned_from->format('d/m/Y').' a '.$audit->planned_until->format('d/m/Y')],
        ['label' => 'Realizada', 'value' => $audit->started_at ? $audit->started_at->format('d/m/Y').($audit->closed_at ? ' a '.$audit->closed_at->format('d/m/Y') : '') : null],
        ['label' => 'Auditor coordenador', 'value' => $audit->leadAuditor?->name ?? $audit->external_auditor],
        ['label' => 'Outros auditores', 'value' => implode(', ', $auditors) ?: null],
        ['label' => 'Área', 'value' => $audit->department?->name],
        ['label' => 'Responde pela área', 'value' => $audit->auditee?->name],
    ]);

    $tally = $audit->checks->whereNotNull('verdict')->countBy('verdict');
    $summary = $tally->isEmpty() ? '' : ControlledDocument::keyValueGrid(collect(AuditCheck::VERDICTS)->map(fn (string $label, string $key): array => ['label' => $label, 'value' => (string) ($tally[$key] ?? 0)])->values()->all());

    $findings = $audit->checks->whereIn('verdict', AuditCheck::FINDINGS)->sortBy(fn (AuditCheck $check): int => array_search($check->verdict, AuditCheck::FINDINGS, true));
    $findingsHtml = $findings->map(function (AuditCheck $check) use ($linked): string {
        $record = $linked[$check->id] ?? null;

        return '<tr><td>'.e($check->reference()).'</td><td>'.e($check->clause ?: '—').'</td><td><strong>'.e(AuditCheck::VERDICTS[$check->verdict]).'</strong></td>'
            .'<td>'.nl2br(e($check->evidence), false).'</td><td>'.e($record['nc_number'] ?? '—').'</td></tr>';
    })->implode('');
    $findingsHtml = $findingsHtml === '' ? ($closed ? '<p class="doc-text">Nenhuma constatação.</p>' : '')
        : '<table class="doc-results doc-plain"><thead><tr><th style="width:13%;">Referência</th><th style="width:9%;">Cláusula</th><th style="width:17%;">Constatação</th><th>Evidência</th><th style="width:17%;">Não conformidade</th></tr></thead><tbody>'.$findingsHtml.'</tbody></table>';

    $checklist = $audit->checks->sort(fn (AuditCheck $a, AuditCheck $b): int => version_compare($a->clause ?? '99', $b->clause ?? '99') ?: $a->position <=> $b->position)
        ->map(fn (AuditCheck $check): string => '<tr><td>'.e($check->clause ?: '—').'</td><td>'.e($check->question).'</td><td>'.e(AuditCheck::VERDICTS[$check->verdict] ?? '').'</td><td>'.nl2br(e((string) $check->evidence), false).'</td></tr>')->implode('');
    $checklist = $checklist === '' ? '' : '<table class="doc-results doc-plain"><thead><tr><th style="width:9%;">Cláusula</th><th style="width:41%;">Questão</th><th style="width:15%;">Resposta</th><th>Evidência</th></tr></thead><tbody>'.$checklist.'</tbody></table>';

    $text = fn (?string $value): string => filled($value) ? '<p class="doc-text">'.nl2br(e($value), false).'</p>' : '';
    $closing = ! $closed ? '' : ControlledDocument::keyValueGrid([
        ['label' => 'Encerrada por', 'value' => $audit->closedBy?->name],
        ['label' => 'Encerrada em', 'value' => $audit->closed_at?->format('d/m/Y H:i')],
    ]);
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identification],
        ['Âmbito', $text($audit->scope)],
        ['Conclusão', $text($audit->conclusion)],
        ['Resumo', $summary],
        ['Constatações', $findingsHtml],
        ['Pontos fortes', $text($audit->strengths)],
        ['Lista de verificação', $checklist],
        ['Encerramento', $closing],
    ]) !!}
    {!! ControlledDocument::endMark($closed ? 'relatório' : 'plano') !!}
@endsection
