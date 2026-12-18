<?php

namespace App\Enums;

/**
 * How a non-conformity is signed off once its cause is treated (ISO/IEC 17025
 * clause 8.7). The effectiveness of the action is always verified; with three
 * steps a separate closure follows, with two the verification closes it.
 */
enum NonConformityClosure: int implements LaboratoryApprovalFlow
{
    case TWO_STEPS = 2;
    case THREE_STEPS = 3;

    public static function fromLevels(mixed $levels): self
    {
        return self::tryFrom((int) $levels) ?? self::THREE_STEPS;
    }

    /** The effectiveness verification also closes the dossier. */
    public function verificationCloses(): bool
    {
        return $this === self::TWO_STEPS;
    }

    /** @return list<string> */
    public function steps(): array
    {
        return $this->verificationCloses()
            ? ['Resolução', 'Verificação da eficácia e encerramento']
            : ['Resolução', 'Verificação da eficácia', 'Encerramento'];
    }

    /** @return list<array{key: string, line: string, role: string}> */
    public function signoffs(): array
    {
        return [
            ['key' => 'resolved', 'line' => 'Resolvido por', 'role' => 'Resolução'],
            ...($this->verificationCloses()
                ? [['key' => 'verified', 'line' => 'Verificado e encerrado por', 'role' => 'Eficácia e encerramento']]
                : [
                    ['key' => 'verified', 'line' => 'Verificado por', 'role' => 'Eficácia da acção'],
                    ['key' => 'closed', 'line' => 'Encerrado por', 'role' => 'Encerramento'],
                ]),
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::TWO_STEPS => 'Duas etapas',
            self::THREE_STEPS => 'Três etapas',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::TWO_STEPS => 'Quem verifica a eficácia da acção encerra o dossier no mesmo passo.',
            self::THREE_STEPS => 'A eficácia é verificada e o dossier é encerrado depois, num passo próprio.',
        };
    }

    /**
     * @return list<array{value: int, label: string, description: string, steps: list<string>, signoffs: list<array{key: string, line: string, role: string}>}>
     */
    public static function options(): array
    {
        return array_map(fn (self $closure): array => [
            'value' => $closure->value,
            'label' => $closure->label(),
            'description' => $closure->description(),
            'steps' => $closure->steps(),
            'signoffs' => $closure->signoffs(),
        ], self::cases());
    }
}
