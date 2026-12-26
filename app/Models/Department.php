<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'departments';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'description',
        'contact',
        'extension',
        'code',
        'supervisor_id',
        'email',
    ];

    protected $table = 'departments';

    protected $dates = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * The person in charge of the department, kept in the `user_id` column.
     */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return Attribute<int|null, int|null>
     */
    protected function supervisorId(): Attribute
    {
        return Attribute::make(
            get: fn (): ?int => $this->user_id,
            set: fn (mixed $value): array => ['user_id' => $value],
        );
    }

    public function scopeActive($query)
    {
        return $query->whereNull('deleted_at');
    }
}
