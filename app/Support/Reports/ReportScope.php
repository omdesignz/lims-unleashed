<?php

namespace App\Support\Reports;

use App\Models\User;

/** For whom, about which laboratory and which days a report is written. */
final readonly class ReportScope
{
    public function __construct(
        public User $reader,
        public int $labId,
        public ReportPeriod $period,
        public ?int $customerId = null,
    ) {}

    /** The same question asked about the period before. */
    public function before(): self
    {
        return new self($this->reader, $this->labId, $this->period->before(), $this->customerId);
    }
}
