<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Board extends Model
{
    use HasFactory;

    public const MENU_NAME = 'boards';

    protected $guarded = [];

    /** A board is its owner's; the people named on one of its cards may work on it too. */
    public function isOpenTo(User $user): bool
    {
        return $this->user_id === $user->id
            || CardMember::query()->where('user_id', $user->id)
                ->whereHas('card', fn ($card) => $card->where('board_id', $this->id))->exists();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lists(): HasMany
    {
        return $this->hasMany(CardList::class)->orderBy('id');
    }
}
