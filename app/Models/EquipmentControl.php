<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\EquipmentControlFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class EquipmentControl extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<EquipmentControlFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'equipment_controls';

    public const STATES = [
        'commissioning' => 'Recepção técnica', 'available' => 'Em serviço',
        'held' => 'Fora de serviço', 'maintenance' => 'Em manutenção', 'calibrating' => 'Em calibração interna',
        'verification' => 'Por verificar', 'review' => 'Por autorizar', 'retired' => 'Retirado de serviço',
    ];

    public const EVENTS = [
        'register' => 'Registou o equipamento', 'configure' => 'Definiu o plano de controlo', 'hold' => 'Retirou de uso',
        'plan' => 'Planeou a intervenção', 'start' => 'Iniciou a manutenção', 'maintenance' => 'Concluiu a manutenção', 'calibration' => 'Registou a calibração', 'assess' => 'Decidiu a calibração',
        'receive' => 'Recebeu para calibração interna', 'cancel' => 'Cancelou a calibração interna',
        'trace' => 'Suspendeu o uso para verificar a rastreabilidade',
        'void' => 'Anulou o certificado de calibração', 'verify' => 'Verificou o equipamento', 'return' => 'Pediu nova verificação',
        'release' => 'Autorizou a utilização', 'retire' => 'Retirou de serviço', 'reactivate' => 'Reabriu para verificação',
        'link' => 'Associou registo da qualidade', 'request' => 'Solicitou verificação', 'withdraw' => 'Retirou o pedido',
        'change' => 'Alterou os dados técnicos', 'stop' => 'Interrompeu a manutenção',
    ];

    protected $fillable = ['lab_id', 'inventory_item_id', 'state', 'owner_id', 'critical', 'procedure', 'interval_days', 'calibration_required'];

    protected static function booted(): void
    {
        static::updating(function (self $record): void {
            if ($record->isDirty('inventory_item_id')) {
                throw new LogicException('An equipment record cannot change instruments.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'events' => 'array', 'critical' => 'boolean', 'impact_required' => 'boolean', 'calibration_required' => 'boolean',
            'verification_due_on' => 'date:Y-m-d', 'verified_on' => 'date:Y-m-d', 'check_after' => 'date:Y-m-d',
            'interval_days' => 'integer', 'owner_id' => 'integer', 'lab_id' => 'integer', 'inventory_item_id' => 'integer',
            'verified_by_id' => 'integer', 'active_task_id' => 'integer', 'certificate_id' => 'integer', 'active_calibration_job_id' => 'integer',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function pendingCalibrationTask(): ?int
    {
        if ($this->calibration_disposition !== 'pending') {
            return null;
        }

        return $this->latestCalibration()['task_id'] ?? null;
    }

    /** @return array<string,mixed>|null */
    public function latestCalibration(): ?array
    {
        $entry = collect($this->events)->reverse()->first(fn (array $event): bool => in_array($event['operation'], ['calibration', 'assess'], true));

        return $entry['details'] ?? null;
    }

    public function reference(): string
    {
        return 'EQ-'.str_pad((string) $this->inventory_item_id, 4, '0', STR_PAD_LEFT);
    }
}
