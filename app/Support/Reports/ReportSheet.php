<?php

namespace App\Support\Reports;

use Illuminate\Support\Collection;

/**
 * What a report says, before anybody decides where it is read: the screen, the PDF, the
 * spreadsheet and the agents all take it from here, so they can never disagree.
 */
final class ReportSheet
{
    /** Most rows a table carries; what is left out is always said. */
    public const ROWS = 500;

    public const FORMATS = ['text', 'date', 'count', 'decimal', 'percent', 'days', 'currency', 'trend'];

    /** @var list<array<string, mixed>> */
    private array $figures = [];

    /** @var list<array{text: string, tone: string}> */
    private array $findings = [];

    /** @var list<array<string, mixed>> */
    private array $charts = [];

    /** @var list<array<string, mixed>> */
    private array $tables = [];

    /**
     * @param  'more'|'less'|null  $better  Which way is good news, when there is one.
     */
    public function figure(string $label, int|float|null $value, string $format = 'count', int|float|null $before = null, ?string $better = null, string $detail = '', bool $alert = false): void
    {
        $change = $value === null || $before === null ? null : round($value - $before, 1);
        $this->figures[] = [
            'label' => $label, 'value' => $value, 'format' => $format, 'before' => $before, 'change' => $change,
            'direction' => $change === null || $better === null || $change == 0 || $before == 0 ? null : (($change > 0) === ($better === 'more') ? 'better' : 'worse'),
            'detail' => $detail, 'alert' => $alert,
        ];
    }

    /** A sentence that says what stands out, so nobody has to find it in the figures. */
    public function finding(string $text, string $tone = 'wait'): void
    {
        $this->findings[] = ['text' => $text, 'tone' => $tone];
    }

    /**
     * @param  list<string>  $categories
     * @param  list<array{name: string, data: list<int|float|null>, tone?: string}>  $series
     */
    public function chart(string $title, string $kind, array $categories, array $series, string $format = 'count', bool $stacked = false): void
    {
        $said = collect($series)->flatMap(fn (array $one): array => $one['data'])->contains(fn (mixed $value): bool => $value !== null && (float) $value !== 0.0);
        if ($said) {
            $this->charts[] = compact('title', 'kind', 'categories', 'series', 'format', 'stacked');
        }
    }

    /**
     * @param  array<string, array{0: string, 1?: string}>  $columns  key => [label, format]
     * @param  iterable<array<string, mixed>>  $rows  `url` in a row makes its first cell a link.
     */
    public function table(string $title, array $columns, iterable $rows, string $note = ''): void
    {
        $rows = Collection::make($rows)->values();
        $this->tables[] = [
            'title' => $title, 'note' => $note, 'total' => $rows->count(),
            'columns' => collect($columns)->map(fn (array $column, string $key): array => ['key' => $key, 'label' => $column[0], 'format' => $column[1] ?? 'text'])->values()->all(),
            'rows' => $rows->take(self::ROWS)->all(),
        ];
    }

    /** @return array{figures: list<array<string, mixed>>, findings: list<array{text: string, tone: string}>, charts: list<array<string, mixed>>, tables: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['figures' => $this->figures, 'findings' => $this->findings, 'charts' => $this->charts, 'tables' => $this->tables];
    }
}
