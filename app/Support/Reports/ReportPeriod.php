<?php

namespace App\Support\Reports;

use Carbon\CarbonImmutable;

/** The days a report covers, the days it is compared with, and the steps its charts take. */
final readonly class ReportPeriod
{
    public const PRESETS = [
        'last_week' => 'Semana passada', 'this_month' => 'Este mês', 'last_month' => 'Mês passado',
        'this_quarter' => 'Este trimestre', 'last_quarter' => 'Trimestre passado',
        'this_year' => 'Este ano', 'last_year' => 'Ano passado', '12m' => 'Últimos 12 meses',
    ];

    /** Longer than this stops being a report and becomes an export. */
    public const LONGEST_YEARS = 3;

    private const MONTHS = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];

    private const MONTH_NAMES = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

    private function __construct(public CarbonImmutable $from, public CarbonImmutable $to, public ?string $preset = null) {}

    public static function preset(string $preset, ?CarbonImmutable $today = null): self
    {
        $today ??= CarbonImmutable::today();
        [$from, $to] = match ($preset) {
            'last_week' => [$today->startOfWeek()->subWeek(), $today->startOfWeek()->subDay()],
            'this_month' => [$today->startOfMonth(), $today],
            'this_quarter' => [$today->startOfQuarter(), $today],
            'last_quarter' => [$today->startOfQuarter()->subQuarter(), $today->startOfQuarter()->subDay()],
            'this_year' => [$today->startOfYear(), $today],
            'last_year' => [$today->startOfYear()->subYear(), $today->startOfYear()->subDay()],
            '12m' => [$today->startOfMonth()->subMonths(11), $today],
            default => [$today->startOfMonth()->subMonth(), $today->startOfMonth()->subDay()],
        };

        return new self($from->startOfDay(), $to->endOfDay(), array_key_exists($preset, self::PRESETS) ? $preset : 'last_month');
    }

    public static function between(string $from, string $to): self
    {
        return new self(CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay());
    }

    /**
     * What it is fair to compare with: whole months against whole months, a quarter or a year
     * still running against the same part of the one before, days against as many days.
     */
    public function before(): self
    {
        if ($this->from->day === 1) {
            $months = match ($this->preset) {
                'this_quarter' => 3,
                'this_year' => 12,
                default => ($this->to->year - $this->from->year) * 12 + $this->to->month - $this->from->month + 1,
            };
            $to = $this->to->subMonthsNoOverflow($months);

            return new self($this->from->subMonths($months), ($this->to->isSameDay($this->to->endOfMonth()) ? $to->endOfMonth() : $to)->endOfDay());
        }
        $days = (int) $this->from->diffInDays($this->to->startOfDay()) + 1;

        return new self($this->from->subDays($days), $this->from->subDay()->endOfDay());
    }

    /** @return array{CarbonImmutable, CarbonImmutable} For columns that keep the hour. */
    public function moments(): array
    {
        return [$this->from, $this->to];
    }

    /** @return array{string, string} For columns that keep only the day. */
    public function dates(): array
    {
        return [$this->from->toDateString(), $this->to->toDateString()];
    }

    public function holds(mixed $moment): bool
    {
        return $moment !== null && CarbonImmutable::parse($moment)->betweenIncluded($this->from, $this->to);
    }

    public function label(): string
    {
        $from = $this->from;
        $to = $this->to;
        $whole = $from->day === 1 && $to->isSameDay($to->endOfMonth());

        return match (true) {
            $whole && $from->isSameMonth($to) => self::MONTH_NAMES[$from->month - 1].' de '.$from->year,
            $whole && $from->month === 1 && $to->month === 12 && $from->year === $to->year => 'Ano de '.$from->year,
            $whole && $from->year === $to->year => self::MONTH_NAMES[$from->month - 1].' a '.self::MONTH_NAMES[$to->month - 1].' de '.$from->year,
            $from->isSameDay($to) => $from->format('d/m/Y'),
            default => $from->format('d/m/Y').' a '.$to->format('d/m/Y'),
        };
    }

    /** Days for a fortnight, weeks for a season, months beyond. */
    public function step(): string
    {
        $days = $this->from->diffInDays($this->to);

        return $days <= 15 ? 'day' : ($days <= 100 ? 'week' : 'month');
    }

    /** @return array<string, string> Every step of the period, the empty ones too: a gap is a value. */
    public function steps(): array
    {
        $steps = [];
        for ($at = CarbonImmutable::parse($this->stepOf($this->from)); $at <= $this->to; $at = $at->add(1, $this->step())) {
            $steps[$at->toDateString()] = $this->step() === 'month' ? self::MONTHS[$at->month - 1].' '.$at->format('y') : $at->max($this->from)->format('d/m');
        }

        return $steps;
    }

    /** The step a moment belongs to. */
    public function stepOf(mixed $moment): string
    {
        $moment = CarbonImmutable::parse($moment);

        return match ($this->step()) {
            'day' => $moment->toDateString(),
            'week' => $moment->startOfWeek()->toDateString(),
            default => $moment->startOfMonth()->toDateString(),
        };
    }

    /** @return array{from: string, to: string, label: string, preset: ?string} */
    public function toArray(): array
    {
        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString(), 'label' => $this->label(), 'preset' => $this->preset];
    }
}
