<?php

namespace App\Traits;

use App\Models\QualityCertificate;
use App\Models\Result;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

trait ISO17025Revisionable
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly($this->getLoggableAttributes())
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName) => $this->getIsoDescription($eventName))
            ->useLogName($this->getLogName())
            ->dontLogIfAttributesChangedOnly(['updated_at']);
    }

    protected function getIsoDescription(string $eventName): string
    {
        $descriptions = [
            'created' => 'Criou um novo registo',
            'updated' => 'Actualizou o registo',
            'deleted' => 'Eliminou o registo',
            'restored' => 'Restaurou o registo',
        ];

        return $descriptions[$eventName] ?? "Acção {$eventName} no registo";
    }

    protected function getLogName(): string
    {
        return class_basename($this).'Log';
    }

    protected function getLoggableAttributes(): array
    {
        // Define which attributes to log based on model
        $loggable = [
            'status',
            'obs',
            'validated_by',
            'validated_at',
            'extra_data',
        ];

        // Add model-specific attributes
        if ($this instanceof QualityCertificate) {
            $loggable = array_merge($loggable, [
                'file_path',
                'validated_by_id',
                'validated_on_behalf_of_id',
            ]);
        } elseif ($this instanceof Result) {
            $loggable = array_merge($loggable, [
                'inserted_value',
                'verified_value',
                'approved_value',
                'insertion_notes',
                'verification_notes',
                'approval_notes',
            ]);
        }

        return $loggable;
    }
}
