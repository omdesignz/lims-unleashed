<?php

namespace App\Http\Controllers;

use App\Services\LabNetworkAccess;
use App\Services\LaboratoryGuide;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

final class LaboratoryGuideController extends Controller
{
    public function show(Request $request, LabNetworkAccess $access, LaboratoryGuide $guide): Response
    {
        $user = $request->user();
        $context = $access->context($user, $request->session()->get('active_lab_id'));
        $lab = $context['active_lab'];
        $overview = $lab && ! $request->session()->has('impersonate')
            ? $guide->overview($user, $lab['id']) : ['paths' => [], 'guide' => null];

        return Inertia::render('User/Guide', [
            ...$overview,
            'confirmsTwoFactorAuthentication' => Features::canManageTwoFactorAuthentication() && $user->hasEnabledTwoFactorAuthentication(),
            'setup' => fn () => match ($overview['guide']['path'] ?? null) {
                'admin' => $guide->setupStatus($overview['guide']['step'], $lab['id']),
                'samples' => $overview['guide']['step'] === 'intake'
                    ? ['qualified' => $user->authorizedDepartmentsFor('sample_intake_validation', $lab['id']) !== []]
                    : null,
                default => null,
            },
            'coverage' => fn () => isset($overview['paths']['quality']) ? $guide->coverage($lab['id']) : null,
        ]);
    }

    public function update(Request $request, SampleLaboratoryAccess $access, LaboratoryGuide $guide): RedirectResponse
    {
        abort_if($request->session()->has('impersonate'), 403);
        $labId = $access->activeLabId();
        $change = $request->validate([
            'lab_id' => ['required', 'integer', Rule::in([$labId])],
            'revision' => ['required', 'integer', 'min:0'],
            'operation' => ['required', Rule::in(['select', 'review', 'pause', 'restart'])],
            'path' => ['required_unless:operation,pause', 'nullable', 'string', 'max:32'],
            'step' => ['required_if:operation,review', 'nullable', 'string', 'max:32'],
        ], ['lab_id.in' => 'O laboratório activo mudou. Reabra o guia no laboratório correcto.']);

        DB::transaction(fn () => $guide->update($request->user(), $labId, $change));

        return $change['operation'] === 'pause' ? to_route('dashboard') : to_route('users.guide');
    }
}
