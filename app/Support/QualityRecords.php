<?php

namespace App\Support;

use App\Http\Requests\QualityRecordRequest;
use App\Models\Concerns\QualityRecord;
use App\Models\ISOActivityLog;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes the records of the quality system: always in the active laboratory, always over the
 * version the person was looking at, and always with the change kept in the history.
 */
class QualityRecords
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    /**
     * @template TRecord of Model&QualityRecord
     *
     * @param  class-string<TRecord>  $model
     * @param  array<string, mixed>  $values
     * @return TRecord
     */
    public function create(QualityRecordRequest $request, string $model, array $values, string $description): Model
    {
        return DB::transaction(function () use ($request, $model, $values, $description): Model {
            $record = $model::query()->create([...$values, 'lab_id' => $this->access->activeLabId()])->refresh();
            ISOActivityLog::recordQualityChange($record, $request->user(), 'created', $description, []);

            return $record;
        });
    }

    /**
     * @template TRecord of Model&QualityRecord
     *
     * @param  class-string<TRecord>  $model
     * @param  callable(TRecord): void  $apply
     * @return TRecord
     */
    public function change(QualityRecordRequest $request, string $model, int $id, string $event, string $description, callable $apply): Model
    {
        return DB::transaction(function () use ($request, $model, $id, $event, $description, $apply): Model {
            $record = $model::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
            if ($request->validated('revision') !== $record->revision()) {
                throw ValidationException::withMessages(['revision' => 'O registo mudou entretanto. Reabra a versão actual antes de continuar.']);
            }

            return $this->amend($request, $record, $event, $description, $apply);
        });
    }

    /**
     * Changes a record already locked together with the one it belongs to.
     *
     * @template TRecord of Model&QualityRecord
     *
     * @param  TRecord  $record
     * @param  callable(TRecord): mixed  $apply
     * @return TRecord
     */
    public function amend(QualityRecordRequest $request, Model $record, string $event, string $description, callable $apply): Model
    {
        $before = $record->getRawOriginal();
        $apply($record);
        if (! $record->isDirty()) {
            return $record;
        }
        abort_unless($record->save(), 409);
        ISOActivityLog::recordQualityChange($record->refresh(), $request->user(), $event, $description, $before);

        return $record;
    }

    /**
     * @param  class-string<Model&QualityRecord>  $model
     * @param  (callable(Model): void)|null  $check
     */
    public function archive(QualityRecordRequest $request, string $model, int $id, string $description, ?callable $check = null): Model
    {
        return DB::transaction(function () use ($request, $model, $id, $description, $check): Model {
            $record = $model::query()->where('lab_id', $this->access->activeLabId())->lockForUpdate()->findOrFail($id);
            if ($request->validated('revision') !== $record->revision()) {
                throw ValidationException::withMessages(['revision' => 'O registo mudou entretanto. Reabra a versão actual antes de continuar.']);
            }
            if ($check !== null) {
                $check($record);
            }
            $before = $record->getRawOriginal();
            abort_unless($record->delete(), 409);
            ISOActivityLog::recordQualityChange($record, $request->user(), 'archived', $description, $before);

            return $record;
        });
    }
}
