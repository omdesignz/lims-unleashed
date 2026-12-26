<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Card extends Model
{
    use HasFactory;

    public const MENU_NAME = 'boardcards';

    const POSITION_GAP = 60000;

    const POSITION_MIN = 0.00002;

    protected $guarded = [];

    protected $with = ['members'];

    public static function booted()
    {
        static::creating(function ($model) {
            $model->position = self::query()->where('card_list_id', $model->card_list_id)->orderByDesc('position')->first()?->position + self::POSITION_GAP;
        });

        static::saved(function (self $card): void {
            if ($card->position < self::POSITION_MIN) {
                self::query()->where('card_list_id', $card->card_list_id)->orderBy('position')->orderBy('id')->pluck('id')
                    ->each(fn (int $id, int $index) => self::query()->whereKey($id)->toBase()->update(['position' => ($index + 1) * self::POSITION_GAP]));
            }
        });
    }

    public function board(): BelongsTo
    {
        return $this->belongsTo(Board::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(CardMember::class, 'card_id');
    }
}
