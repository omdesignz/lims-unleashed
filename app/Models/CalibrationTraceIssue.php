<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\CalibrationTraceIssueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CalibrationTraceIssue extends Model implements QualityRecord
{
    /** @use HasFactory<CalibrationTraceIssueFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'calibration_trace_issues';

    public const STATES = ['open' => 'Em investigação', 'verification' => 'Por verificar', 'verified' => 'Verificado'];

    public const DISPOSITIONS = ['reinstate' => 'Manter o certificado', 'withdraw' => 'Retirar o certificado'];

    public const EVENTS = [
        'open' => 'Sinalizou um problema de rastreabilidade', 'link' => 'Associou a não conformidade',
        'assess' => 'Registou a avaliação de impacto', 'return' => 'Pediu nova avaliação',
        'verify' => 'Verificou o tratamento do problema', 'assign' => 'Actualizou o seguimento',
    ];

    protected $fillable = ['lab_id', 'reference_id', 'reason', 'owner_id', 'due_on', 'affected', 'state'];

    protected static function booted(): void
    {
        static::updating(function (self $issue): void {
            if ($issue->isDirty(['reference_id', 'reason', 'affected']) || $issue->getOriginal('verified_at')) {
                throw new LogicException('A traceability issue must keep its original evidence and final assessment.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'reference_id' => 'integer', 'owner_id' => 'integer', 'non_conformity_id' => 'integer',
            'assessed_by_id' => 'integer', 'verified_by_id' => 'integer', 'verified_at' => 'datetime',
            'due_on' => 'date:Y-m-d', 'affected' => 'array', 'events' => 'array',
        ];
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(CalibrationStandardCertificate::class, 'reference_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function nonConformity(): BelongsTo
    {
        return $this->belongsTo(VAPNonConformity::class, 'non_conformity_id')->withTrashed();
    }

    public function reference(): string
    {
        return 'RT-'.$this->id;
    }
}
