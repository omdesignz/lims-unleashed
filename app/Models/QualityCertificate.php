<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSampleLaboratory;
use App\Traits\ISO17025Revisionable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\CausesActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class QualityCertificate extends Model implements HasMedia
{
    use BelongsToSampleLaboratory, CausesActivity, HasFactory, InteractsWithMedia, ISO17025Revisionable, SoftDeletes;

    public const MENU_NAME = 'quality_certificates';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'collection_id',
        'cl_id',
        'warehouse_id',
        'customer_id',
        'invoice_id',
        'product_id',
        'code',
        'status',
        'obs',
        'file_path',
        'extra_data',
        'validated_by',
        'validated_by_id',
        'validated_at',
        'validated_on_behalf_of',
        'validated_on_behalf_of_id',
    ];

    protected $table = 'quality_certificates';

    protected $dates = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'boolean',
        'validated_at' => 'datetime',
        // 'verdict' => 'boolean',
    ];

    /**
     * Customer
     *
     * @return Relationship
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withTrashed();
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /**
     * Collection
     *
     * @return Relationship
     */
    public function collection()
    {
        return $this->belongsTo(CollectionProduct::class, 'collection_id');
    }

    // Results

    public function results()
    {
        return $this->hasManyThrough(Result::class, LabCode::class, 'id', 'code_id', 'cl_id', 'id');
    }

    /**
     * Collection
     *
     * @return Relationship
     */
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id')->withTrashed();
    }

    /**
     * Laboratory Codes
     *
     * @return Relationship
     */
    public function lab_code()
    {
        return $this->belongsTo(LabCode::class, 'cl_id');
    }

    public function invoice_item()
    {
        return $this->morphOne(InvoiceItem::class, 'itemable');
    }

    public function quote_item()
    {
        return $this->morphOne(QuoteItem::class, 'itemable');
    }

    public function credit_note_item()
    {
        return $this->morphOne(CreditNoteItem::class, 'itemable');
    }

    /**
     * User
     *
     * @return Relationship
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * Product
     *
     * @return Relationship
     */
    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }

    public function getHasMicrobiologyParametersAttribute()
    {
        return $this?->lab_code?->samples()?->whereRelation('analysis', 'type_id', 2)?->pluck('id')?->count() > 0;
    }

    public function getVerdictAttribute()
    {
        $sampleIDs = $this?->lab_code?->samples()?->whereRelation('analysis', 'type_id', 2)?->pluck('id')?->toArray();

        return Result::whereIn('sample_id', $sampleIDs)->count() == Result::whereIn('sample_id', $sampleIDs)->where('approved_value', '<1')->count();
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(QualityCertificateRevision::class);
    }

    public function currentRevision(): HasOne
    {
        return $this->hasOne(QualityCertificateRevision::class)->where('is_current', true);
    }

    public function scopeReleased(Builder $query): Builder
    {
        return $query->whereNotNull('validated_at')
            ->whereDoesntHave('currentRevision', fn (Builder $revision) => $revision->where('change_type', 'WITHDRAWN'));
    }

    /** Where anyone holding the report confirms it. A report that was not authorised has no such page. */
    public function verificationUrl(): ?string
    {
        return $this->validated_at && filled($this->verification_code) ? route('certificate.verify', $this->verification_code) : null;
    }

    public function revisionKey(): string
    {
        return hash('sha256', json_encode([$this->getKey(), $this->currentRevision?->id,
            $this->only(['obs', 'extra_data', 'validated_by_id', 'validated_at'])], JSON_THROW_ON_ERROR));
    }

    public function getCurrentVersionAttribute(): string
    {
        return $this->currentRevision?->version ?? 'Original';
    }

    public function getValidationSignatureUrlAttribute(): string
    {
        return $this?->getMedia('validation_signature')->count() ? $this?->getFirstMediaPath('validation_signature') : '';
    }

    public function validated_by_user()
    {
        return $this->belongsTo(User::class, 'validated_by_id')->withTrashed();
    }

    public function validated_on_behalf_of_user()
    {
        return $this->belongsTo(User::class, 'validated_on_behalf_of_id')->withTrashed();
    }

    public function registerMediaCollections(): void
    {

        $this->addMediaCollection('validation_signature')
            ->acceptsMimeTypes([
                'image/jpeg',
                'image/png',
            ])
            ->singleFile();
    }
}
