<?php

namespace App\Http\Controllers;

use App\Actions\IssuePortalServiceInvitation;
use App\Http\Requests\IssuePortalServiceInvitationRequest;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\RedirectResponse;

class PortalServiceInvitationController extends Controller
{
    public function store(IssuePortalServiceInvitationRequest $request, SampleLaboratoryAccess $access, IssuePortalServiceInvitation $issue): RedirectResponse
    {
        $invite = $issue->execute($access->activeLabId(), $request->user()->id, $request->validated());

        return back()->with('toast', [
            'title' => $invite->wasRecentlyCreated ? 'Convite emitido' : 'Convite já disponível',
            'message' => 'O cliente pode utilizar o convite no portal até '.$invite->expires_at->format('d/m/Y').'.',
        ]);
    }
}
