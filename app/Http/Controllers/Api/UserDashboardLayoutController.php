<?php

namespace App\Http\Controllers\Api;

use App\Enums\DashboardLayout;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Saves the order a person gave the blocks of one dashboard, or forgets it so
 * the dashboard returns to its default order.
 */
class UserDashboardLayoutController extends Controller
{
    public function update(Request $request, DashboardLayout $dashboard): JsonResponse
    {
        $validated = $request->validate([
            'order' => ['required', 'array', 'min:1', 'max:'.count($dashboard->blocks())],
            'order.*' => ['required', 'string', 'distinct', Rule::in($dashboard->blocks())],
        ]);

        $user = $request->user();
        $user->update([
            'dashboard_layouts' => [...($user->dashboard_layouts ?? []), $dashboard->value => array_values($validated['order'])],
        ]);

        return response()->json(['dashboard' => $dashboard->value, 'order' => array_values($validated['order'])]);
    }

    public function destroy(Request $request, DashboardLayout $dashboard): JsonResponse
    {
        $user = $request->user();
        $layouts = $user->dashboard_layouts ?? [];
        unset($layouts[$dashboard->value]);
        $user->update(['dashboard_layouts' => $layouts ?: null]);

        return response()->json(['dashboard' => $dashboard->value, 'order' => null]);
    }
}
