<?php

namespace App\Models\Concerns;

use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

trait HasDocumentRevisions
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        $loggable = collect($this->fillable ?? [])
            ->reject(fn ($field) => in_array($field, ['unique_hash', 'file_path'], true))
            ->values()
            ->all();

        return LogOptions::defaults()
            ->logOnly($loggable)
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(
                fn (string $eventName) => 'Registo documental '.match ($eventName) {
                    'created' => 'criado',
                    'updated' => 'actualizado',
                    'deleted' => 'eliminado',
                    'restored' => 'restaurado',
                    default => $eventName,
                }
            );
    }

    public function getRevisionCountAttribute(): int
    {
        if (array_key_exists('revision_count', $this->attributes)) {
            return (int) $this->attributes['revision_count'];
        }

        return $this->activitiesAsSubject()->count();
    }

    public function getLastRevisionAtAttribute()
    {
        if (array_key_exists('last_revision_at', $this->attributes)) {
            return $this->attributes['last_revision_at'];
        }

        return optional($this->activitiesAsSubject()->latest('created_at')->first())->created_at;
    }
}
