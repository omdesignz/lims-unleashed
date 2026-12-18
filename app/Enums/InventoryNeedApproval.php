<?php

namespace App\Enums;

/**
 * How many people approve a procurement need before it may become a purchase
 * order. With two, a reviewer confirms the quantities and a different person
 * gives the final approval.
 */
enum InventoryNeedApproval: int implements LaboratoryApprovalFlow
{
    case ONE = 1;
    case TWO = 2;

    public static function fromLevels(mixed $levels): self
    {
        return self::tryFrom((int) $levels) ?? self::ONE;
    }

    public function requiresReview(): bool
    {
        return $this === self::TWO;
    }

    /** @return list<string> */
    public function steps(): array
    {
        return $this->requiresReview()
            ? ['Submissão', 'Revisão', 'Aprovação', 'Pedido de compra']
            : ['Submissão', 'Aprovação', 'Pedido de compra'];
    }

    /** @return list<array{key: string, line: string, role: string}> */
    public function signoffs(): array
    {
        return [
            ...($this->requiresReview() ? [['key' => 'reviewed', 'line' => 'Revisto por', 'role' => 'Revisão das quantidades']] : []),
            ['key' => 'approved', 'line' => 'Aprovado por', 'role' => 'Aprovação da compra'],
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::ONE => 'Uma aprovação',
            self::TWO => 'Duas aprovações',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ONE => 'Uma pessoa aprova as quantidades e liberta a necessidade para compra.',
            self::TWO => 'Uma pessoa revê as quantidades e outra dá a aprovação final.',
        };
    }

    /**
     * @return list<array{value: int, label: string, description: string, steps: list<string>, signoffs: list<array{key: string, line: string, role: string}>}>
     */
    public static function options(): array
    {
        return array_map(fn (self $approval): array => [
            'value' => $approval->value,
            'label' => $approval->label(),
            'description' => $approval->description(),
            'steps' => $approval->steps(),
            'signoffs' => $approval->signoffs(),
        ], self::cases());
    }
}
