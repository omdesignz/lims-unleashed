@php
    use App\Models\QualityRisk;
    use App\Support\ControlledDocument;

    $documentTitle = 'Riscos e Oportunidades';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'RO-'.now()->format('Ymd');
    $controlRows = [['N.º', $documentNumber], ['Em aberto', (string) $risks->count()], ['Emissão', $issueDate]];
    $footerNotice = 'Registos em aberto em '.$issueDate;
    $levels = ['low' => 'Baixo', 'medium' => 'Médio', 'high' => 'Alto', 'critical' => 'Crítico'];
    $rated = fn (?int $likelihood, ?int $impact, string $kind): string => $likelihood === null || $impact === null ? '—'
        : ($likelihood * $impact).' ('.$likelihood.' × '.$impact.')'.($kind === 'risk' ? '<br>'.$levels[QualityRisk::level($likelihood, $impact)] : '');
    $text = fn (?string $value): string => nl2br(e(filled($value) ? $value : '—'), false);

    $table = fn ($group): string => '<table class="doc-results doc-plain"><thead><tr><th style="width:8%;">N.º</th><th style="width:22%;">Descrição</th><th style="width:15%;">Controlos actuais</th><th style="width:9%;">Avaliação</th><th>Tratamento</th><th style="width:11%;">Responsável</th><th style="width:9%;">Pretendido</th><th style="width:9%;">Rever até</th></tr></thead><tbody>'
        .$group->groupBy('area')->map(fn ($own, string $area): string => '<tr class="doc-results-group"><td colspan="8">'.e(QualityRisk::AREAS[$area] ?? $area).'</td></tr>'
            .$own->map(fn (QualityRisk $risk): string => '<tr><td>'.e($risk->reference()).'</td>'
                .'<td><strong>'.e($risk->title).'</strong>'.($risk->effect ? '<br><span class="doc-flag">'.e($risk->effect).'</span>' : '').'</td>'
                .'<td>'.$text($risk->controls).'</td><td>'.$rated($risk->likelihood, $risk->impact, $risk->kind).'</td>'
                .'<td>'.($risk->treatment ? '<strong>'.e(QualityRisk::TREATMENTS[$risk->kind][$risk->treatment] ?? '').'</strong><br>' : '').$text($risk->plan)
                .($risk->plan_done_at ? '<br>Feito a '.$risk->plan_done_at->format('d/m/Y') : ($risk->due_at ? '<br>Até '.$risk->due_at->format('d/m/Y') : '')).'</td>'
                .'<td>'.e($risk->owner?->name ?? '—').'</td><td>'.$rated($risk->target_likelihood, $risk->target_impact, $risk->kind).'</td><td>'.e($risk->next_review_at?->format('d/m/Y') ?? '—').'</td></tr>')->implode(''))->implode('')
        .'</tbody></table>';
    $groups = $risks->groupBy('kind');
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if ($risks->isEmpty())
        <p class="doc-text">Sem riscos nem oportunidades em aberto.</p>
    @else
        {!! ControlledDocument::sections([
            ['Riscos', $groups->has('risk') ? $table($groups['risk']) : ''],
            ['Oportunidades', $groups->has('opportunity') ? $table($groups['opportunity']) : '', ($groups['opportunity'] ?? collect())->count() <= 6],
        ]) !!}
        <p class="doc-notes">Avaliação: probabilidade (1 a 5) × impacto (1 a 5). Baixo até 4, médio até 9, alto até 14, crítico a partir de 15.</p>
    @endif
    {!! ControlledDocument::endMark('documento') !!}
@endsection
