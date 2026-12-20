<?php

namespace App\Support;

use App\Models\ResponsibilityMatrixEntry;

/**
 * Whether the matrix answers for the laboratory: every activity ISO/IEC 17025:2017 expects
 * someone to hold, and in each one who does it, who answers for it and who steps in.
 */
final class ResponsibilityCoverage
{
    /** Activities the standard asks for, by clause: area, activity, what to keep as evidence. */
    public const CATALOGUE = [
        '4.1' => ['Direcção', 'Avaliar riscos à imparcialidade', 'Registo de riscos à imparcialidade'],
        '4.2' => ['Direcção', 'Proteger a informação confidencial dos clientes', 'Compromissos de confidencialidade assinados'],
        '5.6' => ['Direcção', 'Manter e melhorar o sistema de gestão', 'Nomeação do responsável pela qualidade'],
        '6.2' => ['Pessoal', 'Autorizar e acompanhar a competência do pessoal', 'Autorizações e registos de formação'],
        '6.3' => ['Instalações', 'Vigiar as condições ambientais', 'Registos de temperatura e humidade'],
        '6.4' => ['Equipamento', 'Gerir equipamento, manutenção e calibração', 'Programa de calibração e certificados'],
        '6.6' => ['Compras', 'Avaliar fornecedores e aceitar fornecimentos', 'Avaliações de fornecedores e recepções'],
        '7.1' => ['Clientes', 'Rever pedidos, propostas e contratos', 'Proposta aceite e notas da revisão'],
        '7.2' => ['Métodos', 'Seleccionar, verificar e validar métodos', 'Relatório de validação ou verificação'],
        '7.3' => ['Amostragem', 'Planear e executar a amostragem', 'Plano e registo de colheita'],
        '7.4' => ['Amostras', 'Receber, identificar e conservar amostras', 'Registo de recepção'],
        '7.5' => ['Ensaios', 'Executar ensaios e conservar registos técnicos', 'Folhas de trabalho'],
        '7.6' => ['Ensaios', 'Avaliar a incerteza de medição', 'Orçamentos de incerteza aprovados'],
        '7.7' => ['Ensaios', 'Garantir a validade dos resultados', 'Cartas de controlo e ensaios de proficiência'],
        '7.8' => ['Relatórios', 'Rever e autorizar relatórios', 'Relatório assinado'],
        '7.9' => ['Clientes', 'Tratar reclamações', 'Registo da reclamação e resposta ao cliente'],
        '7.10' => ['Qualidade', 'Tratar trabalho não conforme', 'Registo de não conformidade'],
        '7.11' => ['Sistemas', 'Controlar dados, acessos e cópias de segurança', 'Verificação das cópias de segurança'],
        '8.3' => ['Qualidade', 'Controlar documentos', 'Lista de documentos em vigor'],
        '8.5' => ['Qualidade', 'Acompanhar riscos, oportunidades e melhorias', 'Registo de riscos e oportunidades'],
        '8.7' => ['Qualidade', 'Conduzir acções correctivas e verificar a eficácia', 'Análise de causa e verificação'],
        '8.8' => ['Qualidade', 'Planear e realizar auditorias internas', 'Programa e relatórios de auditoria'],
        '8.9' => ['Direcção', 'Conduzir a revisão pela gestão', 'Acta da revisão'],
    ];

    /**
     * @param  list<int>  $members  active people of the laboratory
     * @return list<string> no_responsible|no_accountable|no_deputy|gone|expired
     */
    public static function issues(ResponsibilityMatrixEntry $entry, array $members): array
    {
        $state = $entry->state();
        if ($state !== 'live') {
            return $state === 'expired' ? ['expired'] : [];
        }
        $holders = array_filter([$entry->responsible_user_id, $entry->accountable_user_id, $entry->deputy_user_id]);

        return array_keys(array_filter([
            'no_responsible' => $entry->responsible_user_id === null,
            'no_accountable' => $entry->accountable_user_id === null,
            'gone' => array_diff($holders, $members) !== [],
            'no_deputy' => $entry->responsible_user_id !== null && $entry->deputy_user_id === null,
        ]));
    }

    /**
     * Clauses no activity in the matrix answers to.
     *
     * @param  iterable<ResponsibilityMatrixEntry>  $entries
     * @return list<array{clause: string, process_area: string, activity: string, evidence: string}>
     */
    public static function missing(iterable $entries): array
    {
        $covered = [];
        foreach ($entries as $entry) {
            if (in_array($entry->state(), ['live', 'scheduled'], true)) {
                $covered[(string) $entry->clause] = true;
            }
        }
        $missing = [];
        foreach (self::CATALOGUE as $clause => [$area, $activity, $evidence]) {
            if (! isset($covered[$clause])) {
                $missing[] = ['clause' => (string) $clause, 'process_area' => $area, 'activity' => $activity, 'evidence' => $evidence];
            }
        }

        return $missing;
    }
}
