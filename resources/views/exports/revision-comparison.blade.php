@php
    use App\Support\ControlledDocument;

    $documentTitle = 'Comparação de Revisões';
    $documentNumber = (string) ($certificate->code ?? $certificate->id);
    $issueDate = now()->format('d/m/Y H:i');
    $controlRows = [
        ['Relatório n.º', $documentNumber],
        ['Revisões', $revisionA->version.' e '.$revisionB->version],
        ['Emissão', $issueDate],
    ];
    $footerNotice = 'Registo das alterações ao relatório de ensaio (ISO/IEC 17025, 7.8.8).';
    $describe = fn ($revision): string => e((string) $revision->version).'<br>'.e((string) $revision->change_type).'<br>'.nl2br(e((string) $revision->change_reason), false);
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    <table class="doc-parties doc-plain"><tr>
        <td class="doc-party"><div class="doc-party-label">Revisão A</div><div class="doc-party-lines">{!! $describe($revisionA) !!}</div></td>
        <td class="doc-party"><div class="doc-party-label">Revisão B</div><div class="doc-party-lines">{!! $describe($revisionB) !!}</div></td>
    </tr></table>

    <div class="doc-section">
        <div class="doc-section-title">Diferenças</div>
        <table class="doc-results doc-plain">
            <thead>
                <tr>
                    <th style="width:26%;">Campo</th>
                    <th>Versão {{ $revisionA->version }}</th>
                    <th>Versão {{ $revisionB->version }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($differences as $section)
                    <tr><th colspan="3">{{ $section['label'] }}</th></tr>
                    @foreach ($section['items'] as $change)
                        <tr>
                            <td>{{ $change['label'] }}</td>
                            @foreach ([$change['valueA'], $change['valueB']] as $value)
                                <td>{{ is_bool($value) ? ($value ? 'Sim' : 'Não') : (is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : ($value ?? '—')) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="3">Nenhuma diferença detectada.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {!! ControlledDocument::endMark('documento') !!}
@endsection
