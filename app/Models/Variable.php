<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Variable extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'variables';

    protected $guarded = [];

    public function formula(): BelongsTo
    {
        return $this->belongsTo(Formula::class)->withTrashed();
    }
}
