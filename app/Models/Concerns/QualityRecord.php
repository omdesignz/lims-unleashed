<?php

namespace App\Models\Concerns;

/** A record whose every change is kept with who made it and what it was before. */
interface QualityRecord
{
    /** The name its history is kept under. */
    public const LOG = 'quality_records';
}
