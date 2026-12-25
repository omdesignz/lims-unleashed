@php
    use App\Models\QualityRisk;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $documentTitle = 'Riscos e oportunidades';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'RO-'.now()->format('Ymd');
    $controlRows = [['N.º', $documentNumber], ['Em aberto', (string) $risks->count()], ['Emissão', $issueDate]];
    $footerNotice = 'Registos em aberto em '.$issueDate;
    $tasks = ['implement' => 'Executar', 'verify' => 'Verificar', 'review' => 'Avaliar', 'measure' => 'Medida'];
    $brief = fn (?string $value, int $limit = 140): string => e(Str::limit(Str::squish((string) $value), $limit, '…'));
    $table = function ($group) use ($rows, $tasks, $brief): string {
        $body = '';
        foreach ($group->groupBy('area') as $area => $records) {
            foreach ($records as $risk) {
                $item = $rows[$risk->id];
                $target = $item['target'] ? ($risk->kind === 'risk' ? '≤ ' : '≥ ').$item['target'] : '—';
                $score = $item['score'] ? $item['score'].'<br>('.$risk->likelihood.' × '.$risk->impact.')' : 'Por avaliar';
                $strategy = $risk->treatment ? '<strong>'.e(QualityRisk::TREATMENTS[$risk->kind][$risk->treatment]).'</strong><br>' : '';
                $progress = $item['measure_count'] ? '<br>Medidas · '.($item['measure_count'] - $item['pending_count']).'/'.$item['measure_count'] : '';
                $due = $item['deadline'] ? $tasks[$item['task']].'<br>'.Carbon::parse($item['deadline'])->format('d/m/Y') : '—';
                $person = match ($item['task']) {
                    'measure' => $item['measure_owner'],
                    'verify' => $item['reviewer'] ?? 'Gestor de riscos',
                    default => $item['owner'],
                };
                $body .= '<tr><td>'.e($risk->reference()).'</td>'
                    .'<td><strong>'.e($risk->title).'</strong><br>'.e(QualityRisk::AREAS[$area] ?? $area).' · '.e($item['owner'] ?? 'Por atribuir')
                    .($item['source_refs'] ? '<br>'.$brief(implode(', ', $item['source_refs']), 84) : '').'</td>'
                    .'<td>'.$score.'</td><td>'.$target.'</td>'
                    .'<td>'.$strategy.$brief($risk->plan ?: 'Por definir').$progress.'</td>'
                    .'<td>'.$brief($risk->criterion ?: $risk->controls ?: '—').'</td>'
                    .'<td><strong>'.e($item['label']).'</strong>'.($item['blocked'] ? '<br>Aguarda origem' : '').'</td>'
                    .'<td>'.($item['late'] ? '<strong>Em atraso</strong><br>' : '').$due.($person ? '<br>'.e($person) : '').'</td></tr>';
            }
        }

        return '<table class="doc-results doc-plain"><thead><tr><th style="width:7%;">N.º</th><th style="width:20%;">Assunto e responsável</th>'
            .'<th style="width:7%;">Actual</th><th style="width:6%;">Meta</th><th>Plano e medidas</th><th style="width:18%;">Critério ou controlo</th>'
            .'<th style="width:11%;">Situação</th><th style="width:12%;">Próximo prazo</th></tr></thead><tbody>'.$body.'</tbody></table>';
    };
    $groups = $risks->groupBy('kind');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
@endpush

@section('content')
    @if ($risks->isEmpty())
        <p class="doc-text">Sem riscos nem oportunidades em aberto.</p>
    @else
        <p class="doc-text"><strong>{{ $rows->where('late', true)->count() }} em atraso</strong> · {{ $rows->where('stage', 'assess')->count() }} por avaliar · {{ $rows->whereIn('stage', ['verify', 'recheck', 'disposition'])->count() }} a verificar · {{ $rows->where('stage', 'rework')->count() }} sem eficácia</p>
        {!! ControlledDocument::sections([
            ['Riscos', $groups->has('risk') ? $table($groups['risk']) : ''],
            ['Oportunidades', $groups->has('opportunity') ? $table($groups['opportunity']) : '', ($groups['opportunity'] ?? collect())->count() <= 4],
        ]) !!}
        <p class="doc-notes">A avaliação multiplica a probabilidade pelo impacto ou benefício, ambos de 1 a 5. Um risco deve ficar igual ou abaixo da meta. O benefício de uma oportunidade deve igualar ou superar a meta. Consulte a ficha individual para o histórico e a evidência.</p>
    @endif
    {!! ControlledDocument::endMark('documento') !!}
@endsection
