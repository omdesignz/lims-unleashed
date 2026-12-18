<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\LabNetworkAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BrowserSessionController extends Controller
{
    public function renew(Request $request, LabNetworkAccess $laboratories): Response
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'min:1'],
            'lab_id' => ['present', 'nullable', 'integer', 'min:1'],
        ]);
        $account = $request->user();
        abort_unless((int) $data['account_id'] === $account->getAuthIdentifier(), 409);

        $labId = null;
        if ($account instanceof User) {
            $context = $laboratories->context($account, $request->session()->get('active_lab_id'));
            $labId = $context['active_lab']['id'] ?? null;
        }
        abort_unless($labId === (isset($data['lab_id']) ? (int) $data['lab_id'] : null), 409);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request)
    {
        $request->validate([
            'password' => ['required', 'current-password'],
        ]);

        Auth::logoutOtherDevices($request->password);

        $this->deleteOtherSessionRecords($request);

        return back()->with('status', 'other-browser-sessions-terminated');
    }

    public function destroyPortal(Request $request)
    {
        $request->validate([
            'password' => ['required', 'current_password:portal'],
        ]);

        Auth::guard('portal')->logoutOtherDevices($request->password);

        $this->deleteOtherSessionRecords($request);

        return back()->with('status', 'portal-other-browser-sessions-terminated');
    }

    protected function deleteOtherSessionRecords(Request $request)
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->where('id', '!=', $request->session()->getId())
            ->delete();
    }
}
