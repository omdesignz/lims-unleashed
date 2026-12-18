<?php

namespace App\Support;

use App\Enums\InventoryNeedApproval;
use App\Enums\LaboratoryApprovalFlow;
use App\Enums\NonConformityClosure;
use App\Enums\ResultApprovalChain;
use App\Models\VAPLab;

/**
 * The approval flows a laboratory configures, where each is stored and how the
 * settings screen presents it.
 */
class LaboratoryApprovalFlows
{
    /**
     * @var array<string, array{column: string, enum: class-string<LaboratoryApprovalFlow>, title: string, reference: string, record: string, note: string}>
     */
    public const FLOWS = [
        'results' => [
            'column' => 'approval_levels',
            'enum' => ResultApprovalChain::class,
            'title' => 'Resultados e relatório de ensaio',
            'reference' => 'ISO/IEC 17025 · 7.7–7.8',
            'record' => 'Assinaturas no relatório',
            'note' => 'Os resultados ainda por aprovar passam a seguir a nova cadeia. Os já aprovados mantêm as assinaturas registadas.',
        ],
        'non_conformities' => [
            'column' => 'non_conformity_closure_steps',
            'enum' => NonConformityClosure::class,
            'title' => 'Não conformidades',
            'reference' => 'ISO/IEC 17025 · 8.7',
            'record' => 'Registos no dossier',
            'note' => 'Um dossier já verificado mas ainda aberto continua a ser encerrado no seu passo próprio.',
        ],
        'inventory_needs' => [
            'column' => 'inventory_need_approvals',
            'enum' => InventoryNeedApproval::class,
            'title' => 'Necessidades de compra',
            'reference' => 'ISO/IEC 17025 · 6.6',
            'record' => 'Aprovações na necessidade',
            'note' => 'Uma necessidade já revista aguarda a aprovação final. As restantes seguem a nova escolha.',
        ],
    ];

    public function current(VAPLab $lab, string $flow): LaboratoryApprovalFlow
    {
        $definition = self::FLOWS[$flow];

        return $definition['enum']::fromLevels($lab->getAttribute($definition['column']));
    }

    /**
     * @return list<array{key: string, title: string, reference: string, record: string, note: string, value: int, options: list<array<string, mixed>>}>
     */
    public function forPage(VAPLab $lab): array
    {
        return array_map(fn (string $flow): array => [
            'key' => $flow,
            'title' => self::FLOWS[$flow]['title'],
            'reference' => self::FLOWS[$flow]['reference'],
            'record' => self::FLOWS[$flow]['record'],
            'note' => self::FLOWS[$flow]['note'],
            'value' => $this->current($lab, $flow)->value,
            'options' => self::FLOWS[$flow]['enum']::options(),
        ], array_keys(self::FLOWS));
    }
}
