<?php

namespace App\Support;

final readonly class ChromePdfSupport
{
    public bool $executable;

    public bool $available;

    public function __construct(public bool $installed, public ?string $binary)
    {
        $this->executable = $binary !== null && is_file($binary) && is_executable($binary);
        $this->available = $installed && ($binary === null || $this->executable);
    }
}
