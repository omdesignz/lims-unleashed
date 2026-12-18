<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\StaffAccountAccess;
use App\Support\ReportStudioAssetLibrary;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class MediaStudioUploadRequest extends FormRequest
{
    public const MAX_KILOBYTES = 5120;

    public const FORMATS = [
        'image/svg+xml' => 'SVG', 'image/png' => 'PNG', 'image/jpeg' => 'JPEG',
        'image/webp' => 'WebP', 'image/gif' => 'GIF', 'image/avif' => 'AVIF',
    ];

    /** @return array{formats: array<string, string>, maxKilobytes: int} */
    public static function limits(): array
    {
        return ['formats' => self::FORMATS, 'maxKilobytes' => self::MAX_KILOBYTES];
    }

    public function authorize(): bool
    {
        $actor = User::query()->find($this->user()?->id);

        return $actor !== null && app(StaffAccountAccess::class)->isSystemAdministrator($actor);
    }

    /** @return array<string,array<mixed>> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES, 'mimetypes:'.implode(',', array_keys(self::FORMATS))],
            'studio_asset_context' => ['nullable', 'string', Rule::in(['report_studio', 'proposal_studio'])],
            'studio_asset_kind' => ['nullable', 'string', Rule::in(ReportStudioAssetLibrary::STUDIO_UPLOAD_KINDS)],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'file.required' => 'Seleccione um ficheiro para carregar.',
            'file.max' => 'O ficheiro excede o limite de '.(self::MAX_KILOBYTES / 1024).' MB.',
            'file.mimetypes' => 'Use '.Arr::join(array_values(self::FORMATS), ', ', ' ou ').' para media de estúdio.',
        ];
    }
}
