<?php

namespace App\Http\Controllers\ClientPortal;

use App\Actions\RecordComplaintWork;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\RespondToComplaintRequest;
use App\Models\Complaint;
use App\Models\CustomerRequest;
use App\Services\ComplaintConversation;
use App\Services\NonConformityEvidence;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ComplaintResponseController extends Controller
{
    public function origins(Request $request, ComplaintConversation $conversation): JsonResponse
    {
        abort_if($request->session()->has('impersonate'), 403);
        $data = $request->validate([
            'laboratory' => ['required', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);
        $items = CustomerRequest::query()->complaintOrigins($request->user('portal'))
            ->where('lab_id', $data['laboratory'])->matchingRequest($data['search'] ?? null)
            ->latest('id')->limit(15)->get(['id', 'reference', 'title', 'warehouse_id', 'lab_id', 'customer_id', 'submitted_at', 'created_at']);

        return response()->json($conversation->origins($items))->header('Cache-Control', 'private, no-store');
    }

    public function store(RespondToComplaintRequest $request, int $id, RecordComplaintWork $work): RedirectResponse
    {
        $work->customer($request->user('portal'), $id, $request->validated());

        return to_route('portal.requests.conversation', $id)->with('toast', [
            'title' => 'Resposta registada',
            'message' => match ($request->validated('operation')) {
                'accept' => 'O laboratório recebeu a sua confirmação.',
                'dispute' => 'A reclamação foi reaberta para nova análise.',
                default => 'A informação foi enviada à equipa responsável.',
            },
        ]);
    }

    public function receipt(Request $request, int $id, ComplaintConversation $conversation): Response
    {
        $ticket = $this->ticket($request, $id)->load('lab:id,name', 'warehouse:id,name');
        $data = DB::transaction(function () use ($ticket, $conversation): array {
            $record = Complaint::query()->forTicket($ticket)->sharedLock()->firstOrFail();

            return [
                'ticket' => [
                    ...$ticket->only(['title', 'description']),
                    'reference' => $ticket->reference ?: 'REQ-'.$ticket->id,
                    'submitted_at' => $ticket->submitted_at ?? $ticket->created_at,
                    'laboratory' => $ticket->lab->name, 'site' => $ticket->warehouse->name,
                ],
                'progress' => $conversation->progress($record, true),
                'messages' => $conversation->messages($ticket->messages()->oldest('id')->get(), true, $record),
            ];
        });

        return PdfResponse::download(PDF::loadView('PDFs.complaint-receipt', $data), $data['progress']['reference'].'-comprovativo.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, int $id, int $media, NonConformityEvidence $evidence): StreamedResponse
    {
        $record = Complaint::query()->forTicket($this->ticket($request, $id))->firstOrFail();

        return $evidence->download($record, $record->manifest(true), $media);
    }

    private function ticket(Request $request, int $id): CustomerRequest
    {
        abort_if($request->session()->has('impersonate'), 403);

        return CustomerRequest::query()->forPortal($request->user('portal'))->contactable()->where('request_type', 'complaint')->findOrFail($id);
    }
}
