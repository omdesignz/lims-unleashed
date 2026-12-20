<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VAPFileVersion extends Model
{
    use HasUuids;

    public const MENU_NAME = 'v_file_versions';

    protected $table = 'v_file_versions';

    protected $fillable = [
        'file_id',
        'revision_code',
        'content',
        'mime_type',
        'size',
        'checksum',
        'created_by',
        'comment',
        'change_reason',
        'approved_at',
        'approved_by',
        'effective_at',
    ];

    protected $casts = [
        'size' => 'integer',
        'approved_at' => 'datetime',
        'effective_at' => 'datetime',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(VAPFile::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** How the browser may show this revision; anything else is only downloaded. */
    public function preview(): ?string
    {
        $type = (string) $this->mime_type;

        return match (true) {
            $type === 'application/pdf' => 'pdf',
            in_array($type, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true) => 'image',
            str_starts_with($type, 'text/'), in_array($type, ['application/json', 'application/xml'], true) => 'text',
            default => null,
        };
    }
}
