<?php

namespace App\Models;

use App\Models\Concerns\QualityRecord;
use Database\Factories\ReferenceMaterialCertificateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ReferenceMaterialCertificate extends Model implements HasMedia, QualityRecord
{
    /** @use HasFactory<ReferenceMaterialCertificateFactory> */
    use HasFactory, InteractsWithMedia;

    public const LOG = 'reference_material_certificates';

    public const DECISIONS = ['pending' => 'Por verificar', 'returned' => 'A corrigir', 'approved' => 'Verificado', 'withdrawn' => 'Certificado retirado'];

    public const CHECKS = [
        'identity' => 'O produtor, o lote, a matriz e a identificação correspondem ao material recebido.',
        'document' => 'Conferi a origem, a autenticidade e a validade do documento.',
        'values' => 'Os valores, as unidades e a incerteza declarada são adequados ao uso previsto.',
        'chain' => 'Confirmei a rastreabilidade declarada e as condições de conservação.',
    ];

    protected $fillable = [
        'kind', 'number', 'producer', 'producer_lot', 'matrix', 'issued_on', 'expires_on', 'storage',
        'intended_use', 'traceability', 'properties', 'evidence_reference',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
            'chain_snapshot' => 'array', 'properties' => 'array', 'files' => 'array', 'checks' => 'array', 'withdrawal' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $certificate): void {
            $allowed = match ([$certificate->getRawOriginal('decision'), $certificate->decision]) {
                ['pending', 'pending'] => ['files'],
                ['pending', 'approved'], ['pending', 'returned'] => ['decision', 'reviewed_by_id', 'reviewed_at', 'review_note', 'checks'],
                ['approved', 'withdrawn'] => ['decision', 'withdrawal'],
                default => [],
            };
            if (! $allowed || ($certificate->isDirty('files') && $certificate->getRawOriginal('files') !== null)
                || array_diff(array_keys($certificate->getDirty()), [...$allowed, 'updated_at'])) {
                throw new LogicException('A material certificate version cannot be rewritten.');
            }
        });
        static::deleting(fn () => throw new LogicException('Material certificates must be retained.'));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('local');
    }

    public function reference(): string
    {
        return 'MR-'.$this->batch_id.'-V'.$this->version;
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(InventoryBatch::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id')->withTrashed();
    }

    public static function versionUrl(int $batch, int $version): string
    {
        return route('vap-inventory.lots.show', ['batch' => $batch, 'material_version' => $version]).'#material-v'.$version;
    }

    /** @return array{id:int,number:string,version:int,producer:string,kind:string,url?:string} */
    public function identity(?int $batch = null): array
    {
        return $this->only(['id', 'number', 'version', 'producer', 'kind'])
            + ($batch ? ['url' => self::versionUrl($batch, $this->version)] : []);
    }
}
