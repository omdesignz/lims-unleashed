<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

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
        'review_round',
        'designated_approver_id',
        'approval_reason',
        'review_due_at',
        'last_reviewed_at',
        'last_reviewed_by',
        'periodic_reviews',
        'issue',
        'approved_at',
        'approved_by',
        'effective_at',
    ];

    protected $casts = [
        'size' => 'integer',
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'review_round' => 'integer',
        'designated_approver_id' => 'integer',
        'review_due_at' => 'date:Y-m-d',
        'last_reviewed_at' => 'datetime',
        'periodic_reviews' => 'integer',
        'issue' => 'array',
        'approved_at' => 'datetime',
        'effective_at' => 'datetime',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(VAPFile::class, 'file_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function designatedApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designated_approver_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function intact(): bool
    {
        if (! $this->content || ! Storage::exists($this->content)) {
            return false;
        }
        if (! $this->checksum) {
            return true;
        }

        $stream = Storage::readStream($this->content);
        if (! is_resource($stream)) {
            return false;
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_equals($this->checksum, hash_final($hash));
        } finally {
            fclose($stream);
        }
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
