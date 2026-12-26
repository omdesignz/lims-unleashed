<?php

namespace App\Models;

use App\Enums\ResultApprovalChain;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;

class Analysis extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'analysis';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'department_id',
        'sample_id',
        'profile_id',
        'type_id',
        'cl_id',
        'product_id',
        'status',
        'entry_date',
        'init_date',
        'col_date',
        'end_date',
    ];

    protected $table = 'analysis';

    protected $dates = ['created_at', 'updated_at', 'deleted_at', 'entry_date', 'init_date', 'col_date', 'end_date'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'boolean',
    ];

    public function result()
    {
        return $this->morphOne(Result::class, 'resultable');
    }

    public function codeable()
    {
        return $this->morphOne(LabCode::class, 'codeable');
    }

    public function code()
    {
        return $this->belongsTo(LabCode::class, 'cl_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }

    /**
     * Department
     *
     * @return Relationship
     */
    public function department()
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /**
     * Analysis Type
     *
     * @return Relationship
     */
    public function type()
    {
        return $this->belongsTo(AnalysisCategory::class, 'type_id')->withTrashed();
    }

    /**
     * Profile
     *
     * @return Relationship
     */
    public function profile()
    {
        return $this->belongsTo(Profile::class)->withTrashed();
    }

    /**
     * Sample
     *
     * @return Relationship
     */
    public function sample()
    {
        return $this->belongsTo(Sample::class);
    }

    public function results()
    {
        return $this->hasManyThrough(Result::class, Sample::class, 'id', 'sample_id', 'id');
    }

    public function scopeInsert($query)
    {
        return $query->whereHas('sample', function ($q) {
            $q->whereDoesntHave('results');
        })
            ->whereNull('end_date');
    }

    public function scopeVerify($query)
    {
        return $query->whereHas('sample', function ($q) {
            $q->whereHas('results', function ($q) {
                $q->whereNotNull('inserted_date')
                    ->whereNull('verified_date');
            })
                ->whereDoesntHave('results', function ($q) {
                    $q->whereNotNull('verified_date');
                });
        })
            ->whereNull('end_date'); // ✅ Exclude archived
    }

    /**
     * Analyses whose results wait for approval: every result verified, or with
     * a two-approval chain, every result entered.
     */
    public function scopeApprove($query, ?ResultApprovalChain $chain = null)
    {
        $previous = ($chain ?? ResultApprovalChain::THREE_LEVELS)->requiresVerification() ? 'verified_date' : 'inserted_date';

        return $query->whereHas('sample', function ($q) use ($previous) {
            $q->whereHas('results', function ($q) use ($previous) {
                $q->whereNotNull($previous)
                    ->whereNull('approved_date');
            })
                ->whereDoesntHave('results', function ($q) {
                    $q->whereNotNull('approved_date');
                })
                ->whereDoesntHave('results', function ($q) use ($previous) {
                    $q->whereNull($previous);
                });
        })
            ->whereNull('end_date'); // ✅ Exclude archived
    }

    public function scopeArchived($query)
    {
        return $query->whereNotNull('end_date')
            ->whereHas('sample', function ($q) {
                $q->whereDoesntHave('results', function ($q) {
                    $q->whereNull('approved_date'); // No unapproved results
                });
            });
    }

    public function scopeByParameters(Builder $q, $parameters): void
    {

        $q->whereHas('profile', function ($q) use ($parameters) {
            $q->whereHas('parameters', function ($q) use ($parameters) {
                $q->whereIn('parameter_id', explode(',', $parameters));
            });
        });
    }

    public static function getAllowedFilters(): array
    {
        return [
            AllowedFilter::partial('entry_date'),
            AllowedFilter::partial('init_date'),
            AllowedFilter::callback('col_date', function (Builder $query, array $value): void {
                if (! empty($value['start'])) {
                    $query->where('col_date', '>=', Carbon::parse($value['start'])->startOfDay());
                }
                if (! empty($value['end'])) {
                    $query->where('col_date', '<=', Carbon::parse($value['end'])->endOfDay());
                }
            }),
            AllowedFilter::partial('end_date'),
            AllowedFilter::partial('code.code'),
            AllowedFilter::partial('product.name'),
            AllowedFilter::exact('status'),

            AllowedFilter::partial('department.name'),
            AllowedFilter::partial('created_at'),
            AllowedFilter::callback('globalFilter', function (Builder $query, mixed $value): void {
                $query->matchingSearch(is_array($value) ? implode(',', $value) : (string) $value);
            }),
            AllowedFilter::trashed(),
        ];
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function matchingSearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $matches) use ($search): void {
            $pattern = '%'.$search.'%';
            $matches->whereRaw('CAST(analysis.entry_date AS TEXT) ILIKE ?', [$pattern]);

            foreach (['code' => 'code', 'sample' => 'code', 'profile' => 'name', 'product' => 'name', 'department' => 'name'] as $relation => $column) {
                $matches->orWhereHas($relation, fn (Builder $related): Builder => $related->whereLike($column, $pattern));
            }
        });
    }

    public static function getAllowedSorts(): array
    {
        return [
            'created_at',
            AllowedSort::callback('department.name', function (Builder $query, bool $descending): void {
                $query->orderBy(Department::query()->select('name')->whereColumn('departments.id', 'analysis.department_id'), $descending ? 'desc' : 'asc');
            }),
            AllowedSort::callback('profile.name', function (Builder $query, bool $descending): void {
                $query->orderBy(Profile::query()->select('name')->whereColumn('profiles.id', 'analysis.profile_id'), $descending ? 'desc' : 'asc');
            }),
            'col_date',
            'status',
        ];
    }

    public static function getColumns(): array
    {
        return [
            [
                'name' => trans('gestlab.general.labels.analysis.cl_id'),
                'value' => 'cl',
                'filter_field' => 'code.code',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.general.labels.analysis.department_id'),
                'value' => 'department',
                'filter_field' => 'department.name',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
                'options' => [

                ],
                'config' => [
                    'url' => route('departments.getDepartment'),
                    'label' => 'name',
                    'value' => 'id',
                ],
            ],

            [
                'name' => trans('gestlab.general.labels.analysis.product_id'),
                'value' => 'product',
                'filter_field' => 'product.name',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
                'options' => [

                ],
                'config' => [
                    'url' => route('products.getProduct'),
                    'label' => 'name',
                    'value' => 'id',
                ],
            ],
            [
                'name' => trans('gestlab.general.labels.analysis.col_date'),
                'value' => 'col_date',
                'filter_field' => 'col_date',
                'filterable' => true,
                'type' => 'date',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.general.labels.analysis.status'),
                'value' => 'status',
                'filter_field' => 'status',
                'filterable' => true,
                'type' => 'boolean',
                'booleanLabels' => ['Activa', 'Pendente'],
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.actions.action'),
                'value' => 'actions',
                'filterable' => false,
                'type' => 'actions',
                'format' => '',
                'filter' => '',
            ],
        ];
    }

    public static function getTrashedOptions(): array
    {
        return [
            ['value' => 'only', 'text' => trans('gestlab.general.labels.trashed_only')],
            ['value' => 'with', 'text' => trans('gestlab.general.labels.trashed_with')],
        ];
    }
}
