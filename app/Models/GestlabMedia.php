<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class GestlabMedia extends Model
{
    use HasFactory, SoftDeletes;

    public const MENU_NAME = 'files';

    protected $guarded = [];

    public const TYPES = [
        'image' => [
            'image/gif',
            'image/avif',
            'image/apng',
            'image/png',
            'image/svg+xml',
            'image/webp',
            'image/jpeg',
        ],
        'audio' => [
            'audio/mpeg',
            'audio/aac',
            'audio/wav',
        ],
        'video' => [
            'video/mp4',
            'video/webm',
            'video/mpeg',
            'video/x-msvideo',
        ],
        'document' => [
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/pdf',
        ],
        'archive' => [
            'application/zip',
            'application/x-7z-compressed',
            'application/gzip',
            'application/vnd.rar',
        ],
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function getPreviewUrlAttribute(): string
    {
        return $this->file_type === 'image' ? $this->url : asset("images/file-type-{$this->file_type}.svg");
    }

    public function getUrlAttribute(): string
    {
        return route('media.download', $this->id);
    }

    public function getPathAttribute(): string
    {
        return "media/{$this->created_at->format('Y/m/d')}/{$this->id}/{$this->file_name}";
    }

    public function scopeType(Builder $builder, ?string $type): Builder
    {
        return match ($type) {
            null => $builder,
            'other' => $builder->whereNotIn('mime_type', array_merge(...array_values(self::TYPES))),
            default => $builder->whereIn('mime_type', self::TYPES[$type] ?? []),
        };
    }

    public function scopeMonth(Builder $builder, ?string $date): Builder
    {
        if ($date === null) {
            return $builder;
        }
        $month = CarbonImmutable::createFromFormat('d-m-Y', $date)->startOfMonth();

        return $builder->where('created_at', '>=', $month)->where('created_at', '<', $month->addMonth());
    }

    public function getFileTypeAttribute(): string
    {
        foreach (self::TYPES as $type => $mimes) {
            if (in_array($this->mime_type, $mimes, true)) {
                return $type;
            }
        }

        return 'other';
    }

    public function scopeSearch(Builder $builder, ?string $term): Builder
    {
        return $term === null ? $builder : $builder->whereLike('name', '%'.addcslashes($term, '%_\\').'%');
    }
}
