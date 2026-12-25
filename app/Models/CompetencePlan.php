<?php

namespace App\Models;

use App\Models\Concerns\KeepsQualityHistory;
use App\Models\Concerns\QualityRecord;
use Database\Factories\CompetencePlanFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class CompetencePlan extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<CompetencePlanFactory> */
    use HasFactory, InteractsWithMedia, KeepsQualityHistory;

    public const LOG = 'competence_plans';

    public const OPEN = ['identified', 'planned', 'trained', 'passed'];

    public const STAGES = [
        'identified' => 'Necessidade identificada', 'planned' => 'Formação planeada', 'trained' => 'Por avaliar',
        'passed' => 'Por autorizar', 'authorized' => 'Autorizado', 'suspended' => 'Suspensa', 'withdrawn' => 'Revogada',
        'cancelled' => 'Encerrado sem autorização', 'replaced' => 'Renovada',
    ];

    public const METHODS = [
        'observation' => 'Observação directa', 'practical' => 'Demonstração prática', 'review' => 'Revisão do trabalho',
        'test' => 'Prova de conhecimentos', 'comparison' => 'Comparação de desempenho',
    ];

    public const ACTIVITIES = [
        'sample_intake_validation' => 'Validação da recepção de amostras',
        'insert_results' => 'Registo de resultados', 'verify_results' => 'Verificação de resultados', 'approve_results' => 'Aprovação de resultados',
    ];

    protected $fillable = [
        'lab_id', 'user_id', 'created_by_id', 'capability', 'department_id', 'priority', 'need', 'due_on', 'renewal_of_id',
    ];

    protected $attributes = ['priority' => 'normal', 'status' => 'identified', 'cycle' => 0];

    protected function casts(): array
    {
        return [
            'lab_id' => 'integer', 'user_id' => 'integer', 'created_by_id' => 'integer', 'department_id' => 'integer',
            'trainer_id' => 'integer', 'assessor_id' => 'integer', 'cycle' => 'integer', 'minimum_score' => 'integer', 'score' => 'integer',
            'renewal_of_id' => 'integer', 'qualification_id' => 'integer', 'events' => 'array',
            'scheduled_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d', 'trained_on' => 'date:Y-m-d', 'assessed_on' => 'date:Y-m-d',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function reference(): string
    {
        return 'FC-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function url(): string
    {
        return route('competence-plans.show', $this);
    }

    public function label(): string
    {
        return self::ACTIVITIES[$this->capability] ?? $this->capability;
    }

    public static function manages(User $user): bool
    {
        return $user->can('view_users') && $user->can('edit_users') && ! session()->has('impersonate');
    }

    #[Scope]
    protected function assignedTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $tasks) => $tasks->where('user_id', $user->id)
            ->orWhere('trainer_id', $user->id)->orWhere('assessor_id', $user->id));
    }

    #[Scope]
    protected function visibleTo(Builder $query, User $user, int $lab): void
    {
        $query->where('lab_id', $lab);
        if (! $user->can('view_users')) {
            $query->assignedTo($user);
        }
    }

    #[Scope]
    protected function inTraining(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }

    public function trainee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trainer_id');
    }

    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessor_id');
    }

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function qualification(): BelongsTo
    {
        return $this->belongsTo(PersonnelQualification::class);
    }

    public function renewalOf(): BelongsTo
    {
        return $this->belongsTo(PersonnelQualification::class, 'renewal_of_id');
    }
}
