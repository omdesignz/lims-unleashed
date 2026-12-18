<?php

namespace App\Models;

use App\Actions\SaveGeneralSettings;
use App\Services\StaffAccountHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

class ISOActivityLog extends Activity
{
    public const RETAINED_LOGS = [...StaffAccountHistory::RETAINED_LOGS, EnvironmentalCondition::LOG, ResponsibilityMatrixEntry::LOG, UncertaintySource::LOG, ProficiencyTest::LOG, QualityCertificateRevision::LOG, 'QualityCertificateLog', 'credit_note_issuance', SaveGeneralSettings::LOG];

    /** @param array<string, mixed> $before */
    public static function recordQualityChange(
        EnvironmentalCondition|ResponsibilityMatrixEntry|UncertaintySource|ProficiencyTest $record,
        User $actor,
        string $event,
        string $description,
        array $before,
        ?string $reason = null,
    ): void {
        $properties = ['lab_id' => (int) $record->lab_id, 'old' => $before, 'attributes' => $record->getAttributes()];
        if ($reason !== null) {
            $properties['reason'] = $reason;
        }
        $log = activity($record::LOG)->causedBy($actor)->performedOn($record)->event($event)
            ->withProperties($properties)->log($description);
        if (! self::matchesRecord($log, [
            'log_name' => $record::LOG, 'event' => $event, 'description' => $description,
            'causer_type' => $actor->getMorphClass(), 'causer_id' => $actor->id,
            'subject_type' => $record->getMorphClass(), 'subject_id' => $record->id,
            'properties' => $properties,
        ])) {
            throw ValidationException::withMessages(['history' => 'Não foi possível conservar o histórico. A alteração não foi guardada.']);
        }
    }

    protected $table = 'activity_log';

    protected $casts = [
        'properties' => 'collection',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'custom_fields' => 'array',
    ];

    /** @param Builder<self> $query */
    public function scopeForCertificate(Builder $query, QualityCertificate $certificate): Builder
    {
        return $query->where(function (Builder $records) use ($certificate): void {
            $records->where(fn (Builder $item) => $item->whereIn('subject_type', [$certificate->getMorphClass(), QualityCertificate::class])
                ->where('subject_id', $certificate->id))
                ->orWhere(fn (Builder $item) => $item->whereIn('subject_type', [(new QualityCertificateRevision)->getMorphClass(), QualityCertificateRevision::class])
                    ->whereIn('subject_id', $certificate->revisions()->withTrashed()->select('id')))
                ->when($certificate->collection_id, fn (Builder $records) => $records
                    ->orWhere(fn (Builder $item) => $item->whereIn('subject_type', [(new CollectionProduct)->getMorphClass(), CollectionProduct::class])
                        ->where('subject_id', $certificate->collection_id)));
            if ($certificate->cl_id) {
                $records->orWhere(fn (Builder $item) => $item->whereIn('subject_type', [(new Result)->getMorphClass(), Result::class])
                    ->whereIn('subject_id', Result::withTrashed()->select('id')->where('code_id', $certificate->cl_id)));
            }
        });
    }

    /** @param array<string, mixed> $expected */
    public static function matchesRecord(?Activity $activity, array $expected): bool
    {
        $stored = $activity?->exists ? $activity->newQueryWithoutScopes()->find($activity->id) : null;
        if (! $stored) {
            return false;
        }

        $actual = $stored->only(array_keys($expected));
        $actual['subject_id'] = $stored->subject_id === null ? null : (int) $stored->subject_id;
        $actual['causer_id'] = (int) $stored->causer_id;
        $actual['properties'] = $stored->properties?->all();

        return self::canonical($actual) === self::canonical($expected);
    }

    /** @param array<mixed> $values
     * @return array<mixed>
     */
    private static function canonical(array $values): array
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                $value = self::canonical($value);
            }
        }
        unset($value);
        if (! array_is_list($values)) {
            ksort($values);
        }

        return $values;
    }
}
