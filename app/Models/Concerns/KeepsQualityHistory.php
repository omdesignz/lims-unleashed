<?php

namespace App\Models\Concerns;

use App\Models\ISOActivityLog;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

trait KeepsQualityHistory
{
    use SoftDeletes;

    protected static function bootKeepsQualityHistory(): void
    {
        static::updating(function (self $record): void {
            if ($record->isDirty('lab_id')) {
                throw new LogicException('Quality records cannot change their owning laboratory.');
            }
        });
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    public function revision(): string
    {
        return hash('sha256', json_encode($this->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    public function history(): MorphMany
    {
        return $this->morphMany(ISOActivityLog::class, 'subject')->where('log_name', static::LOG)->latest('id');
    }

    /** @return list<array{id: int, description: string, by: ?string, at: ?string}> What happened to the record, newest first. */
    public function recentHistory(int $limit = 30): array
    {
        return $this->history()->with('causer:id,name')->limit($limit)->get()->map(fn (ISOActivityLog $entry): array => [
            'id' => $entry->id, 'description' => $entry->description, 'by' => $entry->causer?->name, 'at' => $entry->created_at?->toIso8601String(),
        ])->values()->all();
    }
}
