<?php

namespace App\Models;

use App\Actions\SaveGeneralSettings;
use App\Models\Concerns\QualityRecord;
use App\Services\StaffAccountHistory;
use App\Support\Agents\AgentSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\ActivityLogger;

class ISOActivityLog extends Activity
{
    public const RETAINED_LOGS = [...StaffAccountHistory::RETAINED_LOGS, EnvironmentalCondition::LOG, EnvironmentalPlan::LOG, EnvironmentalDeviation::LOG, CalibrationTraceIssue::LOG, CalibrationStandardCertificate::LOG, ReferenceMaterialCertificate::LOG, InventorySupplierAssessment::LOG, ResponsibilityMatrixEntry::LOG, UncertaintySource::LOG, UncertaintyBudget::LOG, ProficiencyTest::LOG, ProficiencyPlan::LOG, ProficiencyFinding::LOG, InternalAudit::LOG, AuditCheck::LOG, ManagementReview::LOG, ManagementReviewDecision::LOG, QualityRisk::LOG, QualityImprovement::LOG, CompetencePlan::LOG, EquipmentControl::LOG, QualityObjective::LOG, QualityObjectiveMeasurement::LOG, MethodValidation::LOG, MethodValidationStudy::LOG, QualityCertificateRevision::LOG, 'QualityCertificateLog', 'credit_note_issuance', SaveGeneralSettings::LOG];

    /** @param array<string, mixed> $before */
    public static function recordQualityChange(
        Model&QualityRecord $record,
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
        $log = self::withAuditValues(activity($record::LOG)->causedBy($actor)->performedOn($record)->event($event), $properties)
            ->log($description);
        if (! self::matchesRecord($log, [
            'log_name' => $record::LOG, 'event' => $event, 'description' => $description,
            'causer_type' => $actor->getMorphClass(), 'causer_id' => $actor->id,
            'subject_type' => $record->getMorphClass(), 'subject_id' => $record->id,
            'properties' => $properties,
        ])) {
            throw ValidationException::withMessages(['history' => 'Não foi possível conservar o histórico. A alteração não foi guardada.']);
        }
    }

    /** Keys that hold before and after values in an entry written the way Activitylog's model events write them. */
    public const CHANGE_KEYS = ['attributes', 'old'];

    /**
     * Activitylog 5 keeps before and after values in attribute_changes and the rest in properties. Entries the app
     * writes itself follow the same split, the one the activity_log migration applied to older entries: `attributes`
     * and `old` move unless `old` is paired with `new`, the app's own shape for a list of earlier records.
     *
     * @param  array<string, mixed>  $properties
     * @return array{properties: array<string, mixed>, changes: array<string, mixed>}
     */
    public static function splitChanges(array $properties): array
    {
        $holdsChanges = array_key_exists('attributes', $properties)
            || (array_key_exists('old', $properties) && ! array_key_exists('new', $properties));

        return $holdsChanges
            ? ['properties' => Arr::except($properties, self::CHANGE_KEYS), 'changes' => Arr::only($properties, self::CHANGE_KEYS)]
            : ['properties' => $properties, 'changes' => []];
    }

    /** @param  array<string, mixed>  $properties */
    public static function withAuditValues(ActivityLogger $logger, array $properties): ActivityLogger
    {
        ['properties' => $properties, 'changes' => $changes] = self::splitChanges($properties);

        return $logger->withProperties($properties)->withChanges($changes);
    }

    protected $table = 'activity_log';

    /** A change made through an agent says which request it came from. The person it acts for stays the author. */
    protected static function booted(): void
    {
        static::created(function (self $entry): void {
            if ($request = app(AgentSession::class)->requestId()) {
                $entry->agentRequests()->attach($request);
            }
        });
    }

    /** @return BelongsToMany<AgentRequest, $this> One at most: what the agent had asked for when this happened. */
    public function agentRequests(): BelongsToMany
    {
        return $this->belongsToMany(AgentRequest::class, 'agent_request_activities', 'activity_id', 'agent_request_id');
    }

    /**
     * Activitylog 4 set batch_uuid on every new entry; 5 dropped batches but the column stays. A null default keeps
     * a new entry's attributes equal to its stored row, which several actions compare to prove the audit was kept.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['batch_uuid' => null];

    protected $casts = [
        'properties' => 'collection',
        'attribute_changes' => 'collection',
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

    /**
     * Expected properties are given as the writer passed them, before and after values included.
     *
     * @param  array<string, mixed>  $expected
     */
    public static function matchesRecord(?Activity $activity, array $expected): bool
    {
        $stored = $activity?->exists ? $activity->newQueryWithoutScopes()->find($activity->id) : null;
        if (! $stored) {
            return false;
        }

        $actual = $stored->only(array_keys($expected));
        $actual['subject_id'] = $stored->subject_id === null ? null : (int) $stored->subject_id;
        $actual['causer_id'] = (int) $stored->causer_id;
        $actual['properties'] = $stored->properties || $stored->attribute_changes
            ? [...($stored->properties?->all() ?? []), ...($stored->attribute_changes?->all() ?? [])]
            : null;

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
