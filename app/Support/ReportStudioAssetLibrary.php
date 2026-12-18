<?php

namespace App\Support;

use App\Http\Requests\MediaStudioUploadRequest;
use App\Models\GestlabMedia;
use App\Models\User;
use App\Services\StaffAccountAccess;
use Illuminate\Support\Facades\Storage;

class ReportStudioAssetLibrary
{
    public const DEFAULT_STUDIO_UPLOAD_KIND = 'uploaded_image';

    public const STUDIO_UPLOAD_KINDS = [
        'uploaded_asset',
        'uploaded_background',
        'uploaded_chart',
        'uploaded_image',
        'uploaded_signature',
        'uploaded_stamp',
    ];

    public static function sourceForKind(string $kind): string
    {
        return match ($kind) {
            'uploaded_asset' => 'Carregamento de ficheiro',
            'uploaded_background' => 'Fundos carregados',
            'uploaded_chart' => 'Gráficos carregados',
            'uploaded_signature' => 'Assinaturas carregadas',
            'uploaded_stamp' => 'Carimbos carregados',
            'uploaded_image' => 'Imagens carregadas',
            default => 'Carregamento do estúdio',
        };
    }

    /** @return array{studioAssets: list<array<string, mixed>>, studioUpload: ?array{formats: array<string, string>, maxKilobytes: int}} */
    public function editorProps(): array
    {
        $actor = User::query()->find(auth()->id());
        if (! $actor || ! app(StaffAccountAccess::class)->isSystemAdministrator($actor)) {
            return ['studioAssets' => [], 'studioUpload' => null];
        }

        return [
            'studioAssets' => GestlabMedia::query()
                ->with('author:id,name')
                ->type('image')
                ->latest('id')
                ->limit(12)
                ->get()
                ->map(fn (GestlabMedia $media): array => $this->metadata($media))
                ->all(),
            'studioUpload' => MediaStudioUploadRequest::limits(),
        ];
    }

    /** @return array<string, mixed> */
    public function assetForMedia(GestlabMedia $media, string $fallback = 'Galeria'): array
    {
        $media->loadMissing('author:id,name');
        $disk = Storage::disk($media->disk);
        abort_unless(! $media->trashed() && $media->file_type === 'image' && $disk->exists($media->path), 404);
        abort_if($disk->size($media->path) > MediaStudioUploadRequest::MAX_KILOBYTES * 1024, 413);
        $contents = $disk->get($media->path);
        abort_if($contents === null, 404);

        return [
            ...$this->metadata($media, $fallback),
            'pdf_url' => 'data:'.$media->mime_type.';base64,'.base64_encode($contents),
        ];
    }

    /** @return array<string, mixed> */
    private function metadata(GestlabMedia $media, string $fallback = 'Galeria'): array
    {
        return [
            'id' => 'gallery-'.$media->id,
            'label' => $media->name,
            'kind' => $media->studio_asset_kind ?: 'gallery_image',
            'source' => $media->studio_asset_source ?: ($media->studio_asset_kind ? self::sourceForKind($media->studio_asset_kind) : $fallback),
            'url' => $media->preview_url,
            'studio_url' => route('media.studio', $media->id),
            'mime_type' => $media->mime_type,
            'file_type' => $media->file_type,
            'size' => $media->size,
            'author' => $media->author?->name,
        ];
    }
}
