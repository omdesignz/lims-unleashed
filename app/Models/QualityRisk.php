<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\QualityRiskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A risk or an opportunity (ISO/IEC 17025:2017, 4.1.4 and 8.5), rated by how likely it is and how much it matters. */
class QualityRisk extends Model implements QualityRecord
{
    /** @use HasFactory<QualityRiskFactory> */
    use HasFactory, KeepsQualityHistory;

    public const LOG = 'quality_risks';

    public const MANAGE = 'manage_risks';

    public const READ = ['view_occurrences', self::MANAGE];

    public const KINDS = ['risk' => 'Risco', 'opportunity' => 'Oportunidade'];

    public const AREAS = [
        'impartiality' => 'Imparcialidade', 'confidentiality' => 'Confidencialidade', 'people' => 'Pessoal', 'facilities' => 'Instalações e ambiente',
        'equipment' => 'Equipamento e rastreabilidade', 'suppliers' => 'Fornecedores', 'methods' => 'Métodos e ensaios', 'samples' => 'Amostras',
        'reports' => 'Resultados e relatórios', 'data' => 'Dados e sistemas', 'customers' => 'Clientes', 'management' => 'Gestão',
    ];

    public const TREATMENTS = [
        'risk' => ['mitigate' => 'Reduzir', 'avoid' => 'Evitar', 'transfer' => 'Transferir', 'accept' => 'Aceitar'],
        'opportunity' => ['pursue' => 'Aproveitar', 'study' => 'Estudar', 'decline' => 'Não seguir'],
    ];

    protected $fillable = [
        'lab_id', 'kind', 'area', 'title', 'cause', 'effect', 'controls', 'likelihood', 'impact', 'target_likelihood', 'target_impact', 'treatment',
        'plan', 'owner_id', 'due_at', 'plan_done_at', 'review_interval_months', 'next_review_at', 'status', 'closed_at', 'audit_check_id', 'created_by_id',
    ];

    protected $attributes = ['kind' => 'risk', 'status' => 'open'];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'likelihood' => 'integer', 'impact' => 'integer', 'target_likelihood' => 'integer', 'target_impact' => 'integer',
            'owner_id' => 'integer', 'review_interval_months' => 'integer', 'audit_check_id' => 'integer',
            'due_at' => 'date:Y-m-d', 'next_review_at' => 'date:Y-m-d', 'plan_done_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    public function reference(): string
    {
        return ($this->kind === 'opportunity' ? 'OP-' : 'RI-').str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /** @return 'low'|'medium'|'high'|'critical' */
    public static function level(int $likelihood, int $impact): string
    {
        $score = $likelihood * $impact;

        return match (true) {
            $score >= 15 => 'critical',
            $score >= 10 => 'high',
            $score >= 5 => 'medium',
            default => 'low',
        };
    }

    /** @return list<'plan_late'|'review_late'|'no_plan'|'no_owner'> What stands in the way of calling it under control. */
    public function issues(): array
    {
        if ($this->status === 'closed') {
            return [];
        }
        $serious = $this->kind === 'risk' && in_array(self::level($this->likelihood, $this->impact), ['high', 'critical'], true);

        return array_keys(array_filter([
            'plan_late' => $this->plan_done_at === null && $this->due_at?->isBefore(today()),
            'review_late' => (bool) $this->next_review_at?->isBefore(today()),
            'no_plan' => $serious && $this->treatment !== 'accept' && blank($this->plan),
            'no_owner' => $this->owner_id === null,
        ]));
    }

    /** @return HasMany<QualityRiskRating, $this> */
    public function ratings(): HasMany
    {
        return $this->hasMany(QualityRiskRating::class, 'risk_id')->orderBy('rated_at')->orderBy('id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function auditCheck(): BelongsTo
    {
        return $this->belongsTo(AuditCheck::class, 'audit_check_id');
    }
}
