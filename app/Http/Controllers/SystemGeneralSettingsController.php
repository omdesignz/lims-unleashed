<?php

namespace App\Http\Controllers;

use App\Actions\SaveGeneralSettings;
use App\Http\Requests\GeneralSettingsRequest;
use App\Http\Resources\GeneralSettingsResource;
use App\Settings\GeneralSettings;
use App\Support\BrandTheme;
use App\Support\DocumentSignature;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SystemGeneralSettingsController extends Controller
{
    public function index(GeneralSettings $settings, DocumentSignature $signature): Response
    {
        abort_if(! auth()->user()->can('view_settings'), 403, '');

        $ready = $signature->ready($settings->app_private_key, $settings->app_public_key);

        return Inertia::render('SystemSettings/Index', [
            'settings' => GeneralSettingsResource::make($settings)->resolve(),
            'settingsRevision' => $settings->revision(),
            'canEdit' => auth()->user()->can('edit_settings'),
            'brandPalettes' => BrandTheme::palettes(),
            'documentLogoUrl' => filled($settings->app_document_logo) && Storage::disk(GeneralSettings::LOGO_DISK)->exists($settings->app_document_logo)
                ? Storage::disk(GeneralSettings::LOGO_DISK)->url($settings->app_document_logo)
                : null,
            'securitySummary' => [
                'signature_ready' => $ready,
                'public_key_sha256' => $ready ? hash('sha256', base64_decode(str_replace(
                    ['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $settings->app_public_key
                ), true)) : null,
                'private_key_configured' => filled($settings->app_private_key),
                'public_key_configured' => filled($settings->app_public_key),
                'validation_number_configured' => filled($settings->app_agt_validation_number),
                'two_factor_supported' => Features::canManageTwoFactorAuthentication(),
            ],
        ]);
    }

    public function update(GeneralSettingsRequest $request, SaveGeneralSettings $save): RedirectResponse
    {
        $save->handle((int) $request->user()->id, $request->safe());

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_updated'),
            ],
        ]);
    }

    /**
     * The logo printed on generated documents: PNG or JPEG, small enough to
     * embed in every PDF.
     */
    public function updateDocumentLogo(Request $request, SaveGeneralSettings $save): RedirectResponse
    {
        abort_if(! $request->user()->can('edit_settings'), 403, '');
        $validated = $request->validate([
            'settings_revision' => GeneralSettingsRequest::REVISION,
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:min_width=32,min_height=32,max_width=4000,max_height=4000'],
        ], [], ['logo' => 'logótipo']);

        $save->replaceLogo((int) $request->user()->id, $validated['settings_revision'], $validated['logo']);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => 'O logótipo dos documentos foi actualizado.',
            ],
        ]);
    }

    public function destroyDocumentLogo(Request $request, SaveGeneralSettings $save): RedirectResponse
    {
        abort_if(! $request->user()->can('edit_settings'), 403, '');
        $validated = $request->validate(['settings_revision' => GeneralSettingsRequest::REVISION]);
        $save->replaceLogo((int) $request->user()->id, $validated['settings_revision'], null);

        return redirect()->back()->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => 'O logótipo dos documentos foi removido.',
            ],
        ]);
    }
}
