<?php

namespace App\Mcp\Tools;

use App\Support\Agents\AgentRequestLog;
use App\Support\Agents\AgentSession;
use App\Support\Agents\RecordDigest;
use App\Support\Agents\StaffRoute;
use App\Support\Reports\LaboratoryReport;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportValue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Ler um relatório')]
#[Description('Escreve um dos relatórios do laboratório para um período: números com a comparação ao período anterior, o que se destaca e as tabelas. Sem report, devolve a lista dos relatórios que esta pessoa pode ler, os períodos e os clientes. Prefira-a a juntar registos à mão.')]
#[IsReadOnly]
#[IsIdempotent]
class RunReport extends AgentTool
{
    /** Enough to write from; the PDF and the workbook have the rest. */
    private const ROWS = 25;

    public function __construct(AgentSession $session, AgentRequestLog $log, private readonly StaffRoute $door, private readonly RecordDigest $digest, private readonly ReportCatalogue $reports)
    {
        parent::__construct($session, $log);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'report' => $schema->string()->description('O relatório, por exemplo activity. Sem ele, vem a lista.'),
            'period' => $schema->string()->enum(array_keys(ReportPeriod::PRESETS))->description('Um período conhecido. Por omissão, last_month.'),
            'from' => $schema->string()->description('A data inicial, AAAA-MM-DD, quando o período não é nenhum dos conhecidos. Com to.'),
            'to' => $schema->string()->description('A data final, AAAA-MM-DD.'),
            'customer_id' => $schema->integer()->description('O id do cliente, só para o relatório customer.'),
        ];
    }

    protected function answer(Request $request): array
    {
        $readable = $this->reports->for($this->session->user());
        if (blank($request->get('report'))) {
            return [
                'reports' => $readable->map(fn (LaboratoryReport $report): array => array_filter(['report' => $report->key(), 'title' => $report->title(), 'answers' => $report->question(), 'needs' => $report->needsCustomer() ? 'customer_id' : null]))->values()->all(),
                'periods' => ReportPeriod::PRESETS,
                ...($readable->contains(fn (LaboratoryReport $report): bool => $report->needsCustomer()) ? ['customers' => $this->reports->customers($this->session->labId())->all()] : []),
            ];
        }

        $asked = array_filter($request->validate([
            'report' => ['required', 'string', 'max:40'], 'period' => ['nullable', 'string', 'max:20'], 'from' => ['nullable', 'string', 'max:10'], 'to' => ['nullable', 'string', 'max:10'], 'customer_id' => ['nullable', 'integer'],
        ]), filled(...));
        $report = $readable->get($asked['report']) ?? throw ValidationException::withMessages(['report' => 'Não existe, ou esta pessoa não o pode ler. Chame run-report sem report para ver os que pode.']);
        if ($report->needsCustomer() && ! isset($asked['customer_id'])) {
            throw ValidationException::withMessages(['customer_id' => 'Este relatório é de um cliente. Chame run-report sem report para ver os clientes.']);
        }
        $content = $this->door->page($this->session->user(), $this->session->laboratory(), 'laboratory-reports.show', $asked)['content'];

        return [
            'report' => $content['title'], 'period' => $content['period'], 'compared_with' => $content['compared'],
            ...($content['customer'] ? ['customer' => $content['customer']['name']] : []),
            'url' => route('laboratory-reports.show', $asked), 'pdf' => route('laboratory-reports.pdf', $asked),
            'figures' => array_map(fn (array $figure): array => array_filter([
                'name' => $figure['label'], 'value' => ReportValue::text($figure['value'], $figure['format']),
                'before' => $figure['before'] === null ? null : ReportValue::text($figure['before'], $figure['format']), 'change' => $figure['direction'], 'note' => $figure['detail'],
            ], filled(...)), $content['figures']),
            'stands_out' => array_column($content['findings'], 'text'),
            'tables' => array_values(array_map($this->table(...), array_filter($content['tables'], fn (array $table): bool => $table['rows'] !== []))),
        ];
    }

    /**
     * @param  array<string, mixed>  $table
     * @return array<string, mixed>
     */
    private function table(array $table): array
    {
        return array_filter([
            'title' => $table['title'], 'total' => $table['total'],
            'rows' => array_map(fn (array $row): array => $this->digest->record([
                ...collect($table['columns'])->mapWithKeys(fn (array $column): array => [$column['label'] => ReportValue::text($row[$column['key']] ?? null, $column['format'])])->reject(fn (string $value): bool => $value === '—')->all(),
                'url' => $row['url'] ?? null,
            ]), array_slice($table['rows'], 0, self::ROWS)),
            'omitted' => max(0, $table['total'] - self::ROWS) ?: null, 'note' => $table['note'],
        ], filled(...));
    }
}
