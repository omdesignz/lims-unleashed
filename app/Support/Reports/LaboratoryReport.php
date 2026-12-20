<?php

namespace App\Support\Reports;

use App\Models\User;
use Illuminate\Support\Collection;

/** One question about the laboratory, answered for a period from the records it already keeps. */
abstract class LaboratoryReport
{
    abstract public function key(): string;

    abstract public function title(): string;

    /** What somebody would ask to want this report. */
    abstract public function question(): string;

    abstract public function group(): string;

    /** Whether this person may read the records it is made from. */
    abstract public function allows(User $reader): bool;

    abstract public function write(ReportSheet $sheet, ReportScope $scope): void;

    /** A report about one customer has to be told which. */
    public function needsCustomer(): bool
    {
        return false;
    }

    /** @param  Collection<array-key, mixed>|array<array-key, mixed>  $values */
    protected function median(Collection|array $values): ?float
    {
        $median = Collection::make($values)->filter(fn (mixed $value): bool => $value !== null)->median();

        return $median === null ? null : round((float) $median, 1);
    }

    protected function share(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /**
     * How many of the rows fall on each step of the period.
     *
     * @param  Collection<array-key, object|array<string, mixed>>  $rows
     * @return list<int>
     */
    protected function perStep(ReportPeriod $period, Collection $rows, string $date): array
    {
        $counts = $rows->filter(fn (mixed $row): bool => $period->holds(data_get($row, $date)))->countBy(fn (mixed $row): string => $period->stepOf(data_get($row, $date)));

        return array_map(fn (string $step): int => $counts[$step] ?? 0, array_keys($period->steps()));
    }

    /** "1 amostra", "3 amostras". */
    protected function counted(int $count, string $one, string $many): string
    {
        return number_format($count, 0, ',', ' ').' '.($count === 1 ? $one : $many);
    }
}
