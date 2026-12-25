<?php

namespace App\Models;

use Database\Factories\CustomerRequestMessageFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerRequestMessage extends Model
{
    /** @use HasFactory<CustomerRequestMessageFactory> */
    use HasFactory;

    protected $fillable = ['body', 'staff_id'];

    public function customerRequest(): BelongsTo
    {
        return $this->belongsTo(CustomerRequest::class);
    }

    /** The site and the laboratory each share an inbox. A null staff ID identifies the site. */
    public function scopeUnreadFor(Builder $query, bool $portal): Builder
    {
        return $query->whereNull('read_at')->whereNull('staff_id', not: $portal);
    }
}
