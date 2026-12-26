<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinancialLaboratory;
use App\Models\Concerns\HasDocumentRevisions;
use App\Traits\HasScopedSequence;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;

class Quote extends Model
{
    use BelongsToFinancialLaboratory;
    use HasDocumentRevisions, HasFactory, HasScopedSequence, SoftDeletes;

    public const MENU_NAME = 'quotes';

    public function draftRevision(): string
    {
        return hash('sha256', $this->getKey().'|'.$this->unique_hash.'|'.$this->obs);
    }

    public function assertEditableDraft(?string $revision): void
    {
        if ($this->invoice_id !== null || $this->converted_to_invoice) {
            throw ValidationException::withMessages(['revision' => 'Esta proforma já foi facturada. Apenas as observações podem ser corrigidas.']);
        }
        if ($revision !== null && $revision !== $this->draftRevision()) {
            throw ValidationException::withMessages(['revision' => 'A proforma foi alterada entretanto. Consulte a versão actual antes de guardar as suas alterações.']);
        }
    }

    private ?array $authoringIdentity = null;

    public function generatedAuthoringIdentity(): ?array
    {
        return $this->authoringIdentity;
    }

    protected $attributes = ['is_service' => false];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'warehouse_id',
        'discount_type',
        'customer_id',
        'quote_no',
        'quote_month',
        'seq',
        'description',
        'internal_ref',
        'file_path',
        'due_date',
        'date',
        'discount',
        'sub_total',
        'total',
        'obs',
        'tax',
        'unique_hash',
        'status',
        'is_original',
        'use_matrix_price',
        'exported_saft',
        'converted_to_invoice',
        'extra_data',
        'is_service',
        'invoice_id',
    ];

    protected $table = 'quotes';

    protected $dates = ['created_at', 'updated_at', 'deleted_at', 'date'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'boolean',
        'is_original' => 'boolean',
        'use_matrix_price' => 'boolean',
        'is_service' => 'boolean',
        'exported_saft' => 'boolean',
        'converted_to_invoice' => 'boolean',
        'extra_data' => AsCollection::class,
    ];

    public function sequence(): array
    {
        return [
            'group' => 'quote_month',
            'fieldName' => 'seq',
        ];
    }

    /**
     * Quote Items
     *
     * @return Relationship
     */
    public function items()
    {
        return $this->hasMany(QuoteItem::class);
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
     * Warehouse
     *
     * @return Relationship
     */
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    /**
     * Customer
     *
     * @return Relationship
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * Invoice
     *
     * @return Relationship
     */
    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Discount Category
     *
     * @return Relationship
     */
    public function discount_category()
    {
        return $this->belongsTo(DiscountCategory::class, 'discount_type')->withTrashed();
    }

    public static function boot()
    {
        parent::boot();

        static::creating(function (Quote $quote) {
            $quote->quote_no = 'PP '.$quote->quote_month.'/'.$quote->seq;
            $quote->authoringIdentity = ['quote_month' => $quote->quote_month, 'seq' => $quote->seq, 'quote_no' => $quote->quote_no];
        });

        static::created(function (Quote $quote) {
            if (filled($quote->unique_hash)) {
                throw new \LogicException('New quotes cannot supply a pre-signed identity.');
            }
            $result = Artisan::call('app:sign-quote-with-hash', ['quote' => $quote->id]);
            $signature = $quote->fresh()->unique_hash;
            if ($result !== 0 || blank($signature)) {
                throw new \LogicException('The quote signature was not persisted.');
            }
            $quote->authoringIdentity['unique_hash'] = $signature;
        });

    }
}
