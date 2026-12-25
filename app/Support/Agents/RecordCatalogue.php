<?php

namespace App\Support\Agents;

use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The registers an agent can look through. Each one is read through its own page, so an agent
 * finds what the person would find there, and nothing else.
 */
class RecordCatalogue
{
    public const PER_PAGE = 25;

    /**
     * list: the page and the part of it that holds the rows. search: whether the page looks for text itself.
     * filters: what the page can be asked for. period: its two date filters. show: the page of one record and
     * the parts of it worth reading. pdf: the document of one record.
     */
    private const TYPES = [
        'samples' => [
            'label' => 'Amostras', 'about' => 'Amostras recebidas, o estado e o prazo de cada uma.',
            'list' => ['vap_samples.queue', 'samples'], 'search' => true,
            'filters' => ['status' => 'POR_INICIAR, EN_PROGRESO, COMPLETADO ou CANCELADO', 'due' => 'overdue, para as que passaram do prazo'],
            'show' => ['vap_samples.show', ['sample', 'analyses', 'workflowSummary', 'qualityControl']], 'pdf' => ['vap_samples.samples.pdf'],
        ],
        'certificates' => [
            'label' => 'Certificados de análise', 'about' => 'Boletins de análise emitidos ou à espera de validação.',
            'list' => ['qualitycertificates.index', 'record'], 'search' => true,
            'filters' => ['state' => 'pending (por validar), validated, withdrawn (retirados) ou archived'],
            'show' => ['qualitycertificates.show', ['record', 'release']], 'pdf' => ['qualitycertificates.getPDF', 'id'],
        ],
        'calibration-jobs' => [
            'label' => 'Ordens de calibração', 'about' => 'Instrumentos recebidos para calibrar, medições, revisão e entrega.',
            'list' => ['calibration.jobs.index', 'jobs'], 'search' => true,
            'filters' => ['stage' => 'received, measuring, review, issued, delivered, cancelled ou overdue'],
            'show' => ['calibration.jobs.show', ['job', 'instrument', 'procedure', 'standards', 'missing', 'certificates', 'previous']],
        ],
        'calibration-instruments' => [
            'label' => 'Instrumentos a calibrar', 'about' => 'Instrumentos de clientes e próprios, com a data da próxima calibração.',
            'list' => ['calibration.instruments.index', 'instruments'], 'search' => true,
            'filters' => ['view' => 'overdue, due, never, customers, own ou retired'],
            'show' => ['calibration.instruments.show', ['instrument', 'jobs', 'trend']],
        ],
        'calibration-standards' => [
            'label' => 'Padrões de calibração', 'about' => 'Padrões de referência, certificados, cadeias de calibração, utilizações e investigações.',
            'list' => ['calibration.standards.index', 'standards'], 'search' => false, 'filters' => [],
            'show' => ['calibration.standards.show', ['standard', 'certificates', 'decisions', 'origins', 'usage', 'jobs']], 'pdf' => ['calibration.standards.pdf'],
        ],
        'nonconformities' => [
            'label' => 'Não conformidades', 'about' => 'Desvios registados, causa, acções e fecho.',
            'list' => ['vap_non_conformities.index', 'nonConformities'], 'search' => true, 'period' => ['start_date', 'end_date'],
            'filters' => ['status' => 'opened, in_progress, resolved ou closed', 'severity' => 'low, medium, high ou critical', 'category' => 'quality, safety, environmental, regulatory ou other', 'scope' => 'mine, unassigned, overdue ou awaiting'],
            'show' => ['vap_non_conformities.show', ['nonConformity', 'related']], 'pdf' => ['vap_non_conformities.export.details.pdf'],
        ],
        'occurrences' => [
            'label' => 'Ocorrências', 'about' => 'Ocorrências do dia-a-dia e o que se fez em cada uma.',
            'list' => ['occurrences.index', 'record'], 'search' => true, 'period' => ['date.start', 'date.end'],
            'filters' => ['stage' => 'new, treating, verify, closed ou overdue'],
            'show' => ['occurrences.show', ['record', 'nonConformities']],
        ],
        'complaints' => [
            'label' => 'Reclamações', 'about' => 'Reclamações de clientes, da recepção ao seguimento e à verificação das acções associadas.',
            'list' => ['complaints.index', 'complaints'], 'search' => true, 'period' => ['start_date', 'end_date'],
            'filters' => ['customer_id' => 'Identificador do cliente', 'status' => 'open, in_review, resolved ou closed', 'severity' => 'low, medium, high ou critical', 'category' => 'delay, results, report, service, billing ou other', 'scope' => 'mine, unassigned, unacknowledged, critical, portal, unread, review, customer, follow_up, overdue, reopened, recheck, silent, missed, accepted ou ever_reopened'],
            'show' => ['complaints.show', ['complaint', 'links', 'dependencies', 'reviewDecisions', 'nonConformities']], 'pdf' => ['complaints.pdf'],
        ],
        'risks' => [
            'label' => 'Riscos e oportunidades', 'about' => 'Riscos e oportunidades, a sua avaliação e o plano de cada um.',
            'list' => ['risks.index', 'risks'], 'search' => 'q', 'filters' => ['kind' => 'risk ou opportunity', 'queue' => 'all, mine, assess, late, verify, rework, high, unassigned ou blocked'],
            'show' => ['risks.show', ['risk', 'ratings', 'reviewDecisions']], 'pdf' => ['risks.report'],
        ],
        'audits' => [
            'label' => 'Auditorias internas', 'about' => 'Auditorias de um ano, com a lista de verificação e o que se encontrou.',
            'list' => ['internal-audits.index', 'audits'], 'search' => false, 'filters' => ['year' => 'o ano, por exemplo 2026; sem ele, o ano corrente'],
            'show' => ['internal-audits.show', ['audit', 'checks', 'nonConformities']], 'pdf' => ['internal-audits.pdf'],
        ],
        'objectives' => [
            'label' => 'Objectivos da qualidade', 'about' => 'Objectivos, metas e o valor de cada período.',
            'list' => ['quality-objectives.index', 'objectives'], 'search' => 'q', 'filters' => ['queue' => 'all, mine, missing, shortfalls, verify, late ou closed'],
            'show' => ['quality-objectives.show', ['objective', 'track', 'linkedRisks', 'reviewDecisions']], 'pdf' => ['quality-objectives.report'],
        ],
        'method-validations' => [
            'label' => 'Validação de métodos', 'about' => 'Métodos validados ou verificados, estudos feitos e conclusão.',
            'list' => ['method-validations.index', 'validations'], 'search' => false, 'filters' => [],
            'show' => ['method-validations.show', ['validation', 'studies']], 'pdf' => ['method-validations.pdf'],
        ],
        'management-reviews' => [
            'label' => 'Revisões pela gestão', 'about' => 'Revisões do sistema de gestão, entradas e decisões.',
            'list' => ['management-reviews.index', 'reviews'], 'search' => 'q', 'filters' => ['status' => 'planned, in_progress, approval ou completed'],
            'show' => ['management-reviews.show', ['review', 'inputs', 'period', 'previous', 'previousDecisions', 'correctiveActions', 'commitments']], 'pdf' => ['management-reviews.pdf'],
        ],
        'control-charts' => [
            'label' => 'Cartas de controlo', 'about' => 'Cartas de controlo interno, limites, pontos e regras violadas.',
            'list' => ['control-charts.index', 'charts'], 'search' => true, 'filters' => ['status' => 'active ou archived'],
            'show' => ['control-charts.show', ['chart', 'limits', 'statistics', 'performance', 'points', 'limitHistory']], 'pdf' => ['control-charts.pdf'],
        ],
        'proficiency-tests' => [
            'label' => 'Ensaios de aptidão', 'about' => 'Rondas interlaboratoriais, prazos e desempenho.',
            'list' => ['proficiency_tests.index', 'record'], 'search' => true,
            'filters' => ['status' => 'o estado da ronda', 'scheme_type' => 'o tipo de programa'],
            'show' => ['proficiency_tests.show', ['test', 'trend', 'followUp', 'milestones', 'nonConformities']],
        ],
        'proficiency-plan' => [
            'label' => 'Plano de participação', 'about' => 'Parâmetros a comparar com outros laboratórios, periodicidade, última ronda e próxima.',
            'list' => ['proficiency_tests.index', 'plan'], 'search' => false, 'filters' => [],
        ],
        'uncertainty-budgets' => [
            'label' => 'Incerteza de medição', 'about' => 'Balanços de incerteza por parâmetro, método e gama.',
            'list' => ['uncertainty-sources.index', 'budgets'], 'search' => false, 'filters' => [],
            'show' => ['uncertainty-budgets.show', ['budget', 'components', 'evidence']], 'pdf' => ['uncertainty-budgets.pdf'],
        ],
        'environmental-plans' => [
            'label' => 'Pontos ambientais', 'about' => 'Planos, limites, periodicidade, estado do equipamento e próxima leitura.',
            'list' => ['environmental-conditions.index', 'plans'], 'search' => false, 'filters' => [],
        ],
        'environmental-deviations' => [
            'label' => 'Desvios ambientais', 'about' => 'Leituras fora dos limites, investigação e confirmação da recuperação.',
            'list' => ['environmental-conditions.index', 'conditions'], 'search' => true, 'period' => ['from', 'to'],
            'always' => ['status' => 'critical'], 'filters' => ['area' => 'o nome da área', 'plan_id' => 'o ponto seleccionado'],
            'show' => ['environmental-conditions.deviations.show', ['reading', 'deviation', 'recovery', 'recoveryIssue', 'lots', 'linkedCase', 'equipment']],
            'pdf' => ['environmental-conditions.deviations.pdf'],
        ],
        'environmental-readings' => [
            'label' => 'Condições ambientais', 'about' => 'Leituras de temperatura, humidade, pressão e CO₂ por área.',
            'list' => ['environmental-conditions.index', 'conditions'], 'search' => true, 'period' => ['from', 'to'],
            'filters' => ['status' => 'critical, pending, within_limits, unresolved, verified ou archived', 'plan_id' => 'o ponto seleccionado', 'area' => 'o nome da área', 'period' => '7, 30 ou 90 dias'],
        ],
        'inventory-items' => [
            'label' => 'Reagentes, consumíveis e equipamentos', 'about' => 'O catálogo do inventário, com stock, validade e calibração.',
            'list' => ['vap-inventory.items.index', 'items'], 'search' => true,
            'filters' => ['inventory_type' => 'material ou equipment', 'attention' => 'reorder, out, expiring, expired ou calibration'],
            'show' => ['vap-inventory.items.show', ['item', 'inventory', 'forecast', 'recentTransactions', 'recentOrders', 'calibrationStatus', 'metrologyStatus', 'daysToExpiry']],
        ],
        'stock-requests' => [
            'label' => 'Necessidades de compra', 'about' => 'Pedidos internos de material e a sua aprovação.',
            'list' => ['vap-inventory.needs.index', 'needs'], 'search' => true, 'filters' => ['status' => 'submitted, approved, rejected ou ordered'],
            'show' => ['vap-inventory.needs.show', ['need', 'approvalFlow']], 'pdf' => ['vap-inventory.needs.pdf'],
        ],
        'purchase-orders' => [
            'label' => 'Encomendas', 'about' => 'Encomendas a fornecedores e a sua recepção.',
            'list' => ['vap-inventory.orders.index', 'orders'], 'search' => true, 'period' => ['date_from', 'date_to'], 'filters' => ['status' => 'o estado da encomenda, por exemplo PENDING'],
            'show' => ['vap-inventory.orders.show', ['order']], 'pdf' => ['vap-inventory.orders.export-pdf'],
        ],
        'maintenance-tasks' => [
            'label' => 'Manutenção', 'about' => 'Tarefas de manutenção e calibração dos equipamentos do laboratório.',
            'list' => ['vap-maintenance.tasks', 'tasks'], 'search' => true, 'period' => ['date_from', 'date_to'],
            'filters' => ['status' => 'overdue, executed, planned, upcoming, due_soon ou scheduled', 'equipment_id' => 'o id do equipamento'],
            'show' => ['vap-maintenance.tasks.show', ['task', 'equipmentHistory']],
        ],
        'proposals' => [
            'label' => 'Propostas', 'about' => 'Propostas comerciais, valores, validade e resposta do cliente.',
            'list' => ['vap-proposals.index', 'proposals'], 'search' => true, 'filters' => ['status' => 'PENDING, REVISED, SENT, VIEWED, ACCEPTED, REJECTED, EXPIRED, READY (por enviar) ou WAITING (à espera de resposta)'],
            'show' => ['vap-proposals.show', ['proposal', 'history']], 'pdf' => ['vap-proposals.download.pdf'],
        ],
        'customers' => [
            'label' => 'Clientes', 'about' => 'Clientes e o que têm em curso.',
            'list' => ['customers.index', 'record'], 'search' => true, 'filters' => [],
            'show' => ['customers.show', ['record', 'customerState']],
        ],
        'customer-sites' => [
            'label' => 'Instalações de clientes', 'about' => 'Moradas e contactos dos clientes.',
            'list' => ['warehouses.index', 'record'], 'search' => true, 'filters' => [],
        ],
        'invoices' => [
            'label' => 'Facturas', 'about' => 'Facturas e valores por receber.',
            'list' => ['invoices.index', 'record'], 'search' => true, 'filters' => ['filter' => 'paid ou unpaid'],
            'show' => ['invoices.show', ['record']], 'pdf' => ['invoices.getPDF', 'id'],
        ],
        'quotes' => [
            'label' => 'Orçamentos', 'about' => 'Orçamentos e facturas pró-forma.',
            'list' => ['quotes.index', 'record'], 'search' => true, 'filters' => [],
            'show' => ['quotes.show', ['record']], 'pdf' => ['quotes.getPDF', 'id'],
        ],
        'documents' => [
            'label' => 'Documentos', 'about' => 'Documentos controlados, revisão em vigor e datas de revisão.',
            'list' => ['file-manager', 'documents'], 'search' => 'q',
            'filters' => ['state' => 'effective, draft, in_review, approved, review_due, unread ou mine', 'type' => 'o tipo de documento'],
            'always' => ['view' => 'register'],
            'show' => ['file-manager.show', ['document', 'versions', 'reading', 'tasks', 'nonConformities']],
        ],
        'parameters' => [
            'label' => 'Parâmetros de ensaio', 'about' => 'Parâmetros que o laboratório analisa.',
            'list' => ['parameters.index', 'record'], 'search' => true, 'filters' => [],
        ],
        'products' => [
            'label' => 'Produtos analisados', 'about' => 'Produtos e matrizes que o laboratório analisa.',
            'list' => ['products.index', 'record'], 'search' => true, 'filters' => [],
        ],
        'departments' => [
            'label' => 'Departamentos', 'about' => 'Departamentos do laboratório.',
            'list' => ['departments.index', 'record'], 'search' => false, 'filters' => [],
        ],
    ];

    public function __construct(private readonly StaffRoute $door, private readonly RecordDigest $digest) {}

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::TYPES);
    }

    /** @return list<string> The registers with a page for each record. */
    public static function readable(): array
    {
        return array_keys(array_filter(self::TYPES, fn (array $type): bool => isset($type['show'])));
    }

    /** @return list<string> The registers whose records have a document. */
    public static function printable(): array
    {
        return array_keys(array_filter(self::TYPES, fn (array $type): bool => isset($type['pdf'])));
    }

    public static function label(string $type): string
    {
        return self::TYPES[$type]['label'];
    }

    /** @return list<array<string, mixed>> What can be asked for, in words. */
    public static function describe(): array
    {
        return array_map(fn (string $type): array => array_filter([
            'type' => $type,
            'label' => self::TYPES[$type]['label'],
            'about' => self::TYPES[$type]['about'],
            'filters' => self::TYPES[$type]['filters'],
            'period' => isset(self::TYPES[$type]['period']),
            'record' => isset(self::TYPES[$type]['show']),
            'document' => isset(self::TYPES[$type]['pdf']),
        ]), self::types());
    }

    /**
     * @param  array{search?: ?string, filters?: ?array<string, mixed>, from?: ?string, to?: ?string, page?: ?int}  $asked
     * @return array{total: int, page: int, pages: int, records: list<array<string, mixed>>}
     */
    public function find(User $user, VAPLab $laboratory, string $type, array $asked): array
    {
        $definition = self::TYPES[$type];
        [$route, $part] = $definition['list'];
        $page = max(1, (int) ($asked['page'] ?? 1));
        $search = trim((string) ($asked['search'] ?? ''));
        $query = [...($definition['always'] ?? []), ...$this->filters($definition, $asked), 'page' => $page];
        if ($search !== '' && $definition['search']) {
            $query[$definition['search'] === true ? 'search' : $definition['search']] = $search;
        }

        $found = $this->door->page($user, $laboratory, $route, $query, [$part])[$part] ?? [];
        $rows = $found['data'] ?? $found;
        $records = array_map(fn (array $row): array => $this->digest->row($row) + ['url' => $this->url($type, $row['id'] ?? null)], array_values($rows));
        $records = array_map(fn (array $row): array => array_filter($row, fn (mixed $value): bool => $value !== null), $records);

        // A page that shows everything at once is looked through and cut into pages here.
        if (! isset($found['data'])) {
            $records = $search === '' || $definition['search'] ? $records : array_values(array_filter($records, fn (array $row): bool => $this->mentions($row, $search)));
            $total = count($records);

            return ['total' => $total, 'page' => $page, 'pages' => (int) max(1, ceil($total / self::PER_PAGE)), 'records' => array_slice($records, ($page - 1) * self::PER_PAGE, self::PER_PAGE)];
        }

        return [
            'total' => (int) ($found['meta']['total'] ?? $found['total'] ?? count($records)),
            'page' => $page,
            'pages' => (int) ($found['meta']['last_page'] ?? $found['last_page'] ?? 1),
            'records' => $records,
        ];
    }

    /** @return array<string, mixed> One record as its page shows it. */
    public function read(User $user, VAPLab $laboratory, string $type, string $id): array
    {
        [$route, $parts] = self::TYPES[$type]['show'];

        return ['url' => $this->url($type, $id), ...$this->digest->record($this->door->page($user, $laboratory, $route, [$id], $parts))];
    }

    /** @return array{string, array<int|string, mixed>} The route that prints one record. */
    public static function document(string $type, string $id): array
    {
        [$route, $parameter] = [...self::TYPES[$type]['pdf'], null];

        return [$route, $parameter === null ? [$id] : [$parameter => $id]];
    }

    public function url(string $type, int|string|null $id): ?string
    {
        $definition = self::TYPES[$type];

        return isset($definition['show']) && $id !== null ? route($definition['show'][0], $id) : null;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function filters(array $definition, array $asked): array
    {
        $filters = array_filter($asked['filters'] ?? [], fn (mixed $value): bool => $value !== null && $value !== '');
        if ($unknown = array_diff_key($filters, $definition['filters'])) {
            $known = $definition['filters'] === [] ? 'Este registo não tem filtros.' : 'Filtros possíveis: '.implode('; ', Arr::map($definition['filters'], fn (string $about, string $name): string => "{$name} ({$about})")).'.';
            throw ValidationException::withMessages(['filters' => 'Não existe o filtro '.implode(', ', array_keys($unknown)).'. '.$known]);
        }

        $query = $filters;
        foreach (['from', 'to'] as $position => $edge) {
            if (blank($asked[$edge] ?? null)) {
                continue;
            }
            if (! isset($definition['period'])) {
                throw ValidationException::withMessages([$edge => 'Este registo não se procura por datas.']);
            }
            Arr::set($query, $definition['period'][$position], $asked[$edge]);
        }

        return $query;
    }

    /** @param  array<string, mixed>  $row */
    private function mentions(array $row, string $search): bool
    {
        $text = Str::lower(Str::ascii(implode(' ', array_filter(Arr::flatten($row), is_scalar(...)))));

        return collect(preg_split('/\s+/', Str::lower(Str::ascii($search))))->every(fn (string $word): bool => str_contains($text, $word));
    }
}
