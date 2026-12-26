<?php

namespace App\Models;

use App\Filters\GlobalFilter;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\QueryBuilder\AllowedFilter;

class OccurrenceCategory extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'occurrence_categories';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'description',
        'code',
    ];

    protected $table = 'occurrence_categories';

    protected $dates = ['created_at', 'updated_at'];

    public static function getAllowedFilters(): array
    {
        return [
            AllowedFilter::partial('name'),
            AllowedFilter::partial('description'),
            AllowedFilter::partial('code'),
            AllowedFilter::partial('created_at'),
            AllowedFilter::custom('globalFilter', new GlobalFilter(['name', 'description', 'code'])),
            AllowedFilter::trashed(),
        ];
    }

    public static function getAllowedSorts(): array
    {
        return [
            'name',
            'created_at',
        ];
    }

    public static function getColumns(): array
    {
        return [
            [
                'name' => trans('lims.general.labels.occurrence_categories.name'),
                'value' => 'name',
                'filterable' => true,
                'type' => 'select',
                'format' => '',
                'filter' => '',
                'options' => [
                    ['value' => 'pending', 'label' => 'Pending'],
                    ['value' => 'approved', 'label' => 'Approved'],
                    ['value' => 'rejected', 'label' => 'Rejected'],
                ],
                'config' => [
                    'url' => route('customers.getCustomer'),
                    'label' => 'name',
                    'value' => 'id',
                ],
            ],
            [
                'name' => trans('lims.general.labels.occurrence_categories.description'),
                'value' => 'description',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('lims.general.labels.created_at'),
                'value' => 'created_at',
                'filterable' => true,
                'type' => 'date',
                'format' => '',
                'filter' => '',
            ],
            // [
            //     'name' => trans('lims.general.labels.trashed'),
            //     'value' => 'trashed',
            //     'filterable' => true,
            //     'type' => 'select',
            //     'format' => '',
            //     'filter' => '',
            //     'options' => [
            //         ['value' => 'only', 'text' => trans('lims.general.labels.trashed_only')],
            //         ['value' => 'with', 'text' => trans('lims.general.labels.trashed_with')]
            //     ]
            // ],
            [
                'name' => trans('lims.actions.edit'),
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
            ['value' => 'only', 'text' => trans('lims.general.labels.trashed_only')],
            ['value' => 'with', 'text' => trans('lims.general.labels.trashed_with')],
        ];
    }
}
