<?php

namespace App\Enums;

/**
 * A choice a laboratory makes about how many people sign a record off. Each
 * choice names its steps and the sign-offs the record will carry.
 */
interface LaboratoryApprovalFlow
{
    public function label(): string;

    public function description(): string;

    /** @return list<string> */
    public function steps(): array;

    /** @return list<array{key: string, line: string, role: string}> */
    public function signoffs(): array;
}
