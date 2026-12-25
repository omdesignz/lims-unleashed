<?php

namespace App\Support;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Services\CalibrationTraceability;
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
        if ($only === []) {
            return collect();
        }
        $blocked = CalibrationTraceability::blocked($labId);

        return CalibrationStandard::query()->where('lab_id', $labId)
            ->when($discipline !== null, fn ($query) => $query->whereIn('discipline', [$discipline, 'other']))
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->with(['certificates', 'inventoryItem' => fn ($item) => $item->where('lab_id', $labId)->equipment()->with(EquipmentStatus::SUMMARY)])
            ->orderBy('code')->get()
            ->mapWithKeys(fn (CalibrationStandard $standard): array => [$standard->id => self::describe($standard, $day, $blocked)]);
    }

    /** @param list<int>|null $blocked
     * @return array<string, mixed> */
    public static function describe(CalibrationStandard $standard, CarbonImmutable $day, ?array $blocked = null): array
    {
        $blocked ??= CalibrationTraceability::blocked((int) $standard->lab_id);
        $standard->certificates->each(fn (CalibrationStandardCertificate $cert) => $cert->setRelation('standard', $standard));
        $past = $standard->certificates->filter(fn (CalibrationStandardCertificate $certificate): bool => $certificate->decision !== 'cancelled' && $certificate->calibrated_at->startOfDay()->lte($day))->values();
        $current = $past->first();
        $equipment = $standard->inventory_item_id ? $standard->inventoryItem : null;
        $previous = $past->skip(1)->whereIn('decision', CalibrationStandardCertificate::HISTORICAL)->first();
        $points = self::points($current, $previous);
        $problem = match (true) {
            $standard->status === 'suspended' => 'Suspenso'.($standard->status_reason ? ': '.$standard->status_reason : ''),
            $standard->status === 'retired' => 'Retirado de uso',
            $current === null => 'Sem certificado nessa data',
            $current->decision === 'withdrawn' => 'Certificado retirado',
            ! in_array($current->decision, CalibrationStandardCertificate::ACCEPTED, true) => 'O certificado aguarda aprovação técnica',
            in_array($current->id, $blocked, true) => 'Cadeia de rastreabilidade sob investigação ou inválida',
            $standard->inventory_item_id && (! $equipment || (int) $equipment->lab_id !== (int) $standard->lab_id || ! EquipmentStatus::summary($equipment)['ready']) => 'Equipamento associado indisponível',
            $equipment && $standard->serial_number && $equipment->serial_number && $equipment->serial_number !== $standard->serial_number => 'O número de série diverge do equipamento associado',
            $points['drift_source'] && in_array($previous->id, $blocked, true) => 'O certificado usado para estimar a deriva está suspenso ou retirado',
            ! $current->covers($day) => 'Calibração vencida a '.$current->due_at->format('d/m/Y'),
            default => null,
        };

        $reference = [
            ...$standard->only(['id', 'code', 'name', 'kind', 'unit', 'discipline', 'serial_number']),
            'coverage_factor' => $current?->coverage_factor ?? 2.0,
            ...$points,
            'problem' => $problem,
            'chain' => $current ? CalibrationTraceability::chain($current) : [],
            'certificate' => $current === null ? null : [
                ...$current->only(['id', 'number', 'issuer', 'accreditation', 'decision']),
                'calibrated_at' => $current->calibrated_at->toDateString(), 'due_at' => $current->due_at->toDateString(),
            ],
        ];

        return [...$reference, 'version' => CalibrationCertificate::hashOf($reference)];
    }

    /** @return array{values:list<array<string,mixed>>,drift_source:?array<string,mixed>} */
    public static function points(?CalibrationStandardCertificate $current, ?CalibrationStandardCertificate $previous): array
    {
        $values = $current ? self::values($current, $current->drift === null ? $previous : null) : [];
        $baseline = $previous && in_array(true, array_column($values, 'derived'), true) ? [
            ...$previous->only(['id', 'number', 'issuer']),
            'calibrated_at' => $previous->calibrated_at->toDateString(),
        ] : null;

        return ['values' => $values, 'drift_source' => $baseline];
    }

    /**
     * Certified values, each with its drift: what the laboratory entered or, failing that, how
     * much the value moved since the certificate before.
     *
     * @return list<array{nominal: float, mark: ?string, value: float, uncertainty: float, drift: float, derived:bool}>
     */
    public static function values(CalibrationStandardCertificate $certificate, ?CalibrationStandardCertificate $previous): array
    {
        $before = $previous === null ? null : ['kind' => $certificate->standard?->kind ?? 'set', 'values' => $previous->values ?? []];

        return array_map(function (array $row) use ($certificate, $before): array {
            $nominal = (float) $row['nominal'];
            $earlier = $before === null ? null : CalibrationEngine::lookup($before, $nominal, $row['mark'] ?? null);

            return [
                'nominal' => $nominal, 'mark' => $row['mark'] ?? null, 'value' => (float) $row['value'], 'uncertainty' => (float) ($row['uncertainty'] ?? 0),
                'derived' => $earlier !== null,
                'drift' => $certificate->drift ?? ($earlier === null ? 0.0 : abs((float) $row['value'] - $nominal - $earlier['correction'])),
            ];
        }, array_values($certificate->values ?? []));
    }
}
