<?php

namespace App\Enums;

use App\Models\Result;

/**
 * The signed approvals a laboratory requires before a test report is issued.
 * Each approval is one signature on the report, so the chain also decides how
 * many people sign it.
 *
 * Results are always entered first. With three approvals a result is then
 * verified and approved, and the report is authorised; with two, verification
 * is left out.
 */
enum ResultApprovalChain: int implements LaboratoryApprovalFlow
{
    case TWO_LEVELS = 2;
    case THREE_LEVELS = 3;

    public static function fromLevels(mixed $levels): self
    {
        return self::tryFrom((int) $levels) ?? self::THREE_LEVELS;
    }

    public function requiresVerification(): bool
    {
        return $this === self::THREE_LEVELS;
    }

    /**
     * The result stages in order, as the results workflow names them.
     *
     * @return list<'analyze'|'verify'|'approve'>
     */
    public function stages(): array
    {
        return $this->requiresVerification() ? ['analyze', 'verify', 'approve'] : ['analyze', 'approve'];
    }

    /**
     * The stages a result must have passed before `$stage` may be recorded.
     *
     * @return list<'inserted'|'verified'>
     */
    public function prerequisites(string $stage): array
    {
        return match ($stage) {
            'verify' => ['inserted'],
            'approve' => $this->requiresVerification() ? ['inserted', 'verified'] : ['inserted'],
            default => [],
        };
    }

    /** The stage a result waits for: analyze, verify, approve, or completed once approved. */
    public function pendingStage(?Result $result): string
    {
        return match (true) {
            $result === null || blank($result->inserted_date) => 'analyze',
            $this->requiresVerification() && blank($result->verified_date) => 'verify',
            blank($result->approved_date) => 'approve',
            default => 'completed',
        };
    }

    /**
     * Who signs the test report, in order.
     *
     * @return list<'verified'|'approved'|'authorised'>
     */
    public function signatures(): array
    {
        return $this->requiresVerification() ? ['verified', 'approved', 'authorised'] : ['approved', 'authorised'];
    }

    /** @return list<string> */
    public function steps(): array
    {
        return [...array_map(fn (string $stage): string => match ($stage) {
            'analyze' => 'Inserção', 'verify' => 'Verificação', default => 'Aprovação',
        }, $this->stages()), 'Autorização do relatório'];
    }

    /** @return list<array{key: string, line: string, role: string}> */
    public function signoffs(): array
    {
        return array_map(fn (string $signature): array => match ($signature) {
            'verified' => ['key' => 'verified', 'line' => 'Verificado por', 'role' => 'Verificação dos resultados'],
            'approved' => ['key' => 'approved', 'line' => 'Aprovado por', 'role' => 'Aprovação dos resultados'],
            default => ['key' => 'authorised', 'line' => 'Autorizado por', 'role' => 'Autorização do relatório'],
        }, $this->signatures());
    }

    public function label(): string
    {
        return match ($this) {
            self::TWO_LEVELS => 'Duas aprovações',
            self::THREE_LEVELS => 'Três aprovações',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::TWO_LEVELS => 'Os resultados são aprovados e o relatório é autorizado. O relatório leva duas assinaturas.',
            self::THREE_LEVELS => 'Os resultados são verificados e aprovados e o relatório é autorizado. O relatório leva três assinaturas.',
        };
    }

    /**
     * @return list<array{value: int, label: string, description: string, stages: list<string>, signatures: list<string>, steps: list<string>, signoffs: list<array{key: string, line: string, role: string}>}>
     */
    public static function options(): array
    {
        return array_map(fn (self $chain): array => [
            'value' => $chain->value,
            'label' => $chain->label(),
            'description' => $chain->description(),
            'stages' => $chain->stages(),
            'signatures' => $chain->signatures(),
            'steps' => $chain->steps(),
            'signoffs' => $chain->signoffs(),
        ], self::cases());
    }
}
