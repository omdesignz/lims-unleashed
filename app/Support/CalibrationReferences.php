<?php

namespace App\Support;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The standards of a laboratory as they stood on a given day, ready for the calculation. */
final class CalibrationReferences
{
    /**
     * @param  list<int>|null  $only
     * @return Collection<int, array<string, mixed>> by standard id
     */
    public static function on(int $labId, CarbonImmutable $day, ?string $discipline = null, ?array $only = null): Collection
    {
        return CalibrationStandard::query()->where('lab_id', $labId)
            ->when($discipline !== null, fn ($query) => $query->whereIn('discipline', [$discipline, 'other']))
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->with('certificates')->orderBy('code')->get()
            ->mapWithKeys(fn (CalibrationStandard $standard): array => [$standard->id => self::describe($standard, $day)]);
    }

    /** @return array<string, mixed> */
    public static function describe(CalibrationStandard $standard, CarbonImmutable $day): array
    {
        // The certificate in force that day: the latest one already issued by then.
        $past = $standard->certificates->filter(fn (CalibrationStandardCertificate $certificate): bool => $certificate->calibrated_at->startOfDay()->lte($day))->values();
        $current = $past->first();
        $problem = match (true) {
            $standard->status === 'suspended' => 'Suspenso'.($standard->status_reason ? ': '.$standard->status_reason : ''),
            $standard->status === 'retired' => 'Retirado de uso',
            $current === null => 'Sem certificado nessa data',
            ! $current->covers($day) => 'Calibração vencida a '.$current->due_at->format('d/m/Y'),
            default => null,
        };

        return [
            ...$standard->only(['id', 'code', 'name', 'kind', 'unit', 'discipline', 'serial_number']),
            'coverage_factor' => $current?->coverage_factor ?? 2.0,
            'values' => $current === null ? [] : self::values($current, $past->get(1)),
            'problem' => $problem,
            'certificate' => $current === null ? null : [
                ...$current->only(['id', 'number', 'issuer', 'accreditation']),
                'calibrated_at' => $current->calibrated_at->toDateString(), 'due_at' => $current->due_at->toDateString(),
            ],
        ];
    }

    /**
     * Certified values, each with its drift: what the laboratory entered or, failing that, how
     * much the value moved since the certificate before.
     *
     * @return list<array{nominal: float, mark: ?string, value: float, uncertainty: float, drift: float}>
     */
    public static function values(CalibrationStandardCertificate $certificate, ?CalibrationStandardCertificate $previous): array
    {
        $before = $previous === null ? null : ['kind' => $certificate->standard?->kind ?? 'set', 'values' => $previous->values ?? []];

        return array_map(function (array $row) use ($certificate, $before): array {
            $nominal = (float) $row['nominal'];
            $earlier = $before === null ? null : CalibrationEngine::lookup($before, $nominal, $row['mark'] ?? null);

            return [
                'nominal' => $nominal, 'mark' => $row['mark'] ?? null, 'value' => (float) $row['value'], 'uncertainty' => (float) ($row['uncertainty'] ?? 0),
                'drift' => $certificate->drift ?? ($earlier === null ? 0.0 : abs((float) $row['value'] - $nominal - $earlier['correction'])),
            ];
        }, array_values($certificate->values ?? []));
    }
}
