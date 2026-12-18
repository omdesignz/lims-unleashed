<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateNotificationPreferencesRequest;
use App\Models\NotificationPreference;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class NotificationPreferenceController extends Controller
{
    public function edit(Request $request): Response
    {
        $saved = $request->user()->notificationPreferences()->get()->keyBy('category');

        return Inertia::render('Profile/NotificationPreferences', [
            'preferences' => collect(NotificationPreference::CATEGORIES)->map(function (array $category, string $key) use ($saved): array {
                $preference = $saved->get($key);

                return [
                    'category' => $key,
                    'label' => $category['label'],
                    'description' => $category['description'],
                    'database_enabled' => $preference?->database_enabled ?? true,
                    'broadcast_enabled' => $preference?->broadcast_enabled ?? true,
                    'mail_enabled' => $preference?->mail_enabled ?? true,
                    'quiet_hours_start' => $preference?->quiet_hours_start ? substr($preference->quiet_hours_start, 0, 5) : null,
                    'quiet_hours_end' => $preference?->quiet_hours_end ? substr($preference->quiet_hours_end, 0, 5) : null,
                    'timezone' => $preference?->timezone ?? config('app.timezone'),
                ];
            })->values(),
        ]);
    }

    public function update(UpdateNotificationPreferencesRequest $request): RedirectResponse
    {
        $user = $request->user();
        $preferences = $request->validated('preferences');

        DB::transaction(function () use ($user, $preferences): void {
            foreach ($preferences as $preference) {
                $user->notificationPreferences()->updateOrCreate(
                    ['category' => $preference['category']],
                    $preference
                );
            }
        });

        return back()->with('toast', [
            'variant' => 'success',
            'title' => 'Preferências guardadas',
            'message' => 'Os próximos alertas respeitarão os canais e o período de silêncio definidos.',
        ]);
    }
}
