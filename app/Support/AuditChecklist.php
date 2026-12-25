<?php

namespace App\Support;

use App\Models\AuditCheck;
use Illuminate\Support\Collection;

/**
 * Questions to start an audit from, by clause of ISO/IEC 17025:2017. They are written to be
 * answered with something the auditor saw, and the auditor changes them at will.
 */
final class AuditChecklist
{
    /** @var array<string, array{string, list<string>}> clause => [subject, questions] */
    public const CLAUSES = [
        '4.1' => ['Imparcialidade', ['Os riscos à imparcialidade estão identificados e foram revistos no último ano?', 'Que pressões comerciais ou financeiras existem e como se evita que afectem os resultados?']],
        '4.2' => ['Confidencialidade', ['Quem trabalha no laboratório, incluindo externos, assinou um compromisso de confidencialidade?', 'O cliente é avisado antes de se divulgar informação sua?']],
        '5' => ['Estrutura', ['A entidade legal, o âmbito das actividades e o organograma estão documentados e actuais?', 'Quem tem autoridade para parar o trabalho quando há um desvio?']],
        '6.2' => ['Pessoal', ['Cada pessoa que assina resultados tem autorização válida para esse ensaio?', 'Há registo de formação, supervisão e acompanhamento da competência?']],
        '6.3' => ['Instalações e ambiente', ['Os limites ambientais dos ensaios estão definidos e as leituras cumprem-nos?', 'O que se fez quando uma leitura saiu dos limites?']],
        '6.4' => ['Equipamento', ['Escolha três equipamentos: a calibração está válida e o erro foi avaliado perante o uso?', 'As verificações intermédias previstas foram feitas e registadas?', 'O equipamento fora de serviço está identificado e isolado?']],
        '6.5' => ['Rastreabilidade metrológica', ['Os certificados de calibração vêm de laboratórios com competência demonstrada?', 'Os materiais de referência em uso têm certificado e estão dentro da validade?']],
        '6.6' => ['Produtos e serviços externos', ['Os fornecedores que afectam resultados estão avaliados e a avaliação está em dia?', 'Os consumíveis críticos foram verificados antes de usar?']],
        '7.1' => ['Pedidos, propostas e contratos', ['O método e a regra de decisão foram acordados com o cliente antes do ensaio?', 'Os desvios ao contrato foram comunicados e aceites?']],
        '7.2' => ['Métodos', ['O método em uso é a edição em vigor e está acessível a quem ensaia?', 'A verificação ou validação cobre a matriz e o intervalo em que o método é usado?']],
        '7.3' => ['Amostragem', ['O plano de amostragem estava disponível no local e foi seguido?', 'O registo de colheita permite reconstituir como, quando e por quem foi colhida?']],
        '7.4' => ['Manuseamento de amostras', ['Siga três amostras da recepção ao descarte: a identificação é inequívoca em todas as fases?', 'O estado na chegada foi registado, e o cliente consultado quando havia dúvida?']],
        '7.5' => ['Registos técnicos', ['Com os registos de um ensaio, outra pessoa conseguiria repeti-lo nas mesmas condições?', 'As alterações conservam o valor original, a data e o autor?']],
        '7.6' => ['Incerteza de medição', ['Há orçamento de incerteza aprovado para os ensaios em que se declara?', 'As contribuições mais pesadas estão justificadas com dados do laboratório?']],
        '7.7' => ['Validade dos resultados', ['O controlo interno é feito com a frequência prevista e os pontos fora de controlo foram tratados?', 'O laboratório participou nos ensaios de proficiência previstos e agiu sobre os resultados?']],
        '7.8' => ['Relato dos resultados', ['Escolha três relatórios: têm tudo o que a norma e o cliente pedem?', 'Os relatórios foram autorizados por quem tem competência para isso?', 'As emendas identificam o relatório que substituem e o que mudou?']],
        '7.9' => ['Reclamações', ['As reclamações foram confirmadas, investigadas e respondidas por quem não esteve no trabalho em causa?']],
        '7.10' => ['Trabalho não conforme', ['Quando houve trabalho não conforme, avaliou-se o efeito em resultados já entregues?', 'Quem autorizou a retoma do trabalho?']],
        '7.11' => ['Dados e informação', ['Os acessos ao sistema correspondem às funções actuais de cada pessoa?', 'As cópias de segurança foram testadas? Os cálculos em folhas de cálculo foram validados?']],
        '8.2' => ['Política e objectivos', ['Os objectivos são conhecidos, medidos e revistos?']],
        '8.3' => ['Controlo de documentos', ['Os documentos nos postos de trabalho são a revisão em vigor?', 'Os documentos externos e os obsoletos estão controlados?']],
        '8.4' => ['Controlo de registos', ['Os registos são legíveis, estão protegidos e conservam-se pelo prazo definido?']],
        '8.5' => ['Riscos e oportunidades', ['As acções sobre os riscos foram feitas e a sua eficácia avaliada?']],
        '8.6' => ['Melhoria', ['A opinião dos clientes é recolhida e usada?']],
        '8.7' => ['Acções correctivas', ['Escolha três acções correctivas: a causa foi encontrada e a eficácia confirmada?']],
        '8.8' => ['Auditorias internas', ['O programa cobre todas as actividades e considera os resultados anteriores?', 'As constatações da última auditoria estão resolvidas?']],
        '8.9' => ['Revisão pela gestão', ['A última revisão tratou todas as entradas previstas e as decisões foram cumpridas?']],
    ];

    /**
     * @param  list<string>  $clauses
     * @return list<array{clause: string, question: string}>
     */
    public static function questions(array $clauses): array
    {
        $found = [];
        foreach (self::CLAUSES as $clause => [, $questions]) {
            if (in_array((string) $clause, $clauses, true)) {
                foreach ($questions as $question) {
                    $found[] = ['clause' => (string) $clause, 'question' => $question];
                }
            }
        }

        return $found;
    }

    /** @return list<array{clause: string, subject: string, questions: int}> */
    public static function options(): array
    {
        $options = [];
        foreach (self::CLAUSES as $clause => [$subject, $questions]) {
            $options[] = ['clause' => (string) $clause, 'subject' => $subject, 'questions' => count($questions)];
        }

        return $options;
    }

    /** The clause of the checklist a question belongs to: 7.8.2.1 is part of 7.8, 5.5 of 5. */
    public static function family(?string $clause): ?string
    {
        $parts = explode('.', (string) $clause);
        foreach ([implode('.', array_slice($parts, 0, 2)), $parts[0]] as $candidate) {
            if (array_key_exists($candidate, self::CLAUSES)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * How far the audits of a period went through the standard.
     *
     * @param  Collection<int, AuditCheck>  $checks  with their audit loaded
     * @return list<array{clause: string, subject: string, state: 'finding'|'audited'|'partial'|'planned'|'missing', audits: list<string>, findings: int, answered: int, questions: int}>
     */
    public static function coverage(Collection $checks): array
    {
        $byClause = $checks->groupBy(fn (AuditCheck $check): string => self::family($check->clause) ?? '');

        return array_map(function (array $option) use ($byClause): array {
            $own = $byClause->get($option['clause'], collect());
            $answered = $own->whereNotNull('verdict');
            $findings = $answered->whereIn('verdict', AuditCheck::FINDINGS)->count();

            return [
                'clause' => $option['clause'], 'subject' => $option['subject'], 'findings' => $findings,
                'answered' => $answered->count(), 'questions' => $own->count(),
                'state' => match (true) {
                    $answered->isNotEmpty() && $answered->count() < $own->count() => 'partial',
                    $findings > 0 => 'finding',
                    $answered->isNotEmpty() => 'audited',
                    $own->isNotEmpty() => 'planned',
                    default => 'missing',
                },
                'audits' => $own->map(fn (AuditCheck $check): string => $check->audit->reference())->unique()->values()->all(),
            ];
        }, self::options());
    }
}
