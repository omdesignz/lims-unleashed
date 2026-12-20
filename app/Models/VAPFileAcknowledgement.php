<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's statement that they have read one revision of a document. */
class VAPFileAcknowledgement extends Model
{
    use HasUuids;

    protected $table = 'v_file_acknowledgements';

    protected $fillable = ['file_id', 'version_id', 'user_id'];

    public function file(): BelongsTo
    {
        return $this->belongsTo(VAPFile::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(VAPFileVersion::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
