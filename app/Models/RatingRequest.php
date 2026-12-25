<?php

namespace App\Models;

use App\Services\RatingLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Spatie\QueryBuilder\AllowedFilter;

class RatingRequest extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'rating_requests';

    public const MENU_NAME = 'rating_requests';

    protected $dates = ['created_at', 'updated_at'];

    //
    protected $fillable = [
        'lab_id',
        'issued_by_id',
        'recipient_customer_id',
        'invitation',
        'criteria_snapshot',
        'expires_at',
        'user_id',
        'rateable_id',
        'rateable_type',
        'rater_id',
        'rater_type',
        'channel',
        'status',
    ];

    protected function casts(): array
    {
        return ['criteria_snapshot' => 'array', 'expires_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $invitation): void {
            if ($invitation->isDirty(['lab_id', 'issued_by_id', 'recipient_customer_id', 'invitation', 'criteria_snapshot', 'expires_at', 'rateable_type', 'rateable_id', 'rater_type', 'rater_id', 'channel', 'user_id'])) {
                throw new LogicException('Issued survey identity and criteria cannot be changed.');
            }
        });
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(VAPLab::class, 'lab_id');
    }

    /** Load display references only while the original customer, site and laboratory still match. */
    public function scopeWithReferences(Builder $invitations, ?User $reader = null): Builder
    {
        $invitations->select('rating_requests.*');
        foreach (RatingLaboratoryAccess::SUBJECT_ACCESS as $type => $permission) {
            if ($reader && ! $reader->can($permission)) {
                continue;
            }

            [$records, $field] = match ($type) {
                'customer_request' => [CustomerRequest::query()->contactable()->where('request_type', '!=', 'complaint'), 'reference'],
                'sample_entry' => [VAPSampleEntry::query()->customerOrigin(), 'code'],
                'proposal' => [VAPProposal::withoutGlobalScope('proposal_laboratory'), 'proposal_no'],
            };
            $invitations->addSelect([$type.'_reference' => $records->select($field)->where('rating_requests.rateable_type', $type)
                ->whereColumn('id', 'rating_requests.rateable_id')->whereColumn('lab_id', 'rating_requests.lab_id')
                ->whereColumn('customer_id', 'rating_requests.recipient_customer_id')->whereColumn('warehouse_id', 'rating_requests.rater_id')]);
        }

        return $invitations;
    }

    public function recipientName(): ?string
    {
        if ($this->channel !== 'portal' || $this->rater_type !== (new Warehouse)->getMorphClass()) {
            return null;
        }
        $site = $this->rater;

        return $site?->email_verified_at && $site->customer_id === $this->recipient_customer_id ? $site->name : null;
    }

    public function response(): HasOne
    {
        return $this->hasOne(Rating::class);
    }

    public function rateable(): MorphTo
    {
        return $this->morphTo();
    }

    public function rater(): MorphTo
    {
        return $this->morphTo();
    }

    public static function getAllowedFilters(): array
    {
        return [
            AllowedFilter::exact('user_id'),
            AllowedFilter::exact('rateable_type'),
            AllowedFilter::exact('rateable_id'),
            AllowedFilter::exact('rater_type'),
            AllowedFilter::exact('rater_id'),
            AllowedFilter::exact('channel'),
            AllowedFilter::exact('status'),
            AllowedFilter::partial('created_at'),
            AllowedFilter::trashed(),
        ];
    }

    public static function getAllowedSorts(): array
    {
        return [
            'id',
            'status',
            'rateable_type',
            'created_at',
        ];
    }

    public static function getColumns(): array
    {
        return [
            [
                'name' => trans('gestlab.rating.labels.user'),
                'value' => 'user_id',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.rateable_type'),
                'value' => 'rateable_type',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.rateable_id'),
                'value' => 'rateable_id',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.rating.labels.status'),
                'value' => 'status',
                'filterable' => true,
                'type' => 'select',
                'format' => '',
                'filter' => '',
                'options' => [
                    ['value' => 'pending', 'label' => trans('gestlab.rating.status.pending')],
                    ['value' => 'completed', 'label' => trans('gestlab.rating.status.completed')],
                ],
            ],
            [
                'name' => trans('gestlab.rating.labels.channel'),
                'value' => 'channel',
                'filterable' => true,
                'type' => 'string',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.general.labels.created_at'),
                'value' => 'created_at',
                'filterable' => true,
                'type' => 'date',
                'format' => '',
                'filter' => '',
            ],
            [
                'name' => trans('gestlab.actions.edit'),
                'value' => 'actions',
                'filterable' => false,
                'type' => 'actions',
                'format' => '',
                'filter' => '',
            ],
        ];
    }
}
