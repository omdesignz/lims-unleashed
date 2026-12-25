<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PrintSampleLabelsRequest;
use App\Models\CustomerRequest;
use App\Services\PortalSampleIntake;
use App\Services\PortalSampleLabels;
use App\Support\PortalSampleLabelPdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class SampleLabelController extends Controller
{
    public function __construct(
        private readonly PortalSampleIntake $intake,
        private readonly PortalSampleLabels $labels,
    ) {}

    private function ticket(Request $request, int $id): CustomerRequest
    {
        abort_if($request->session()->has('impersonate'), 403);

        return CustomerRequest::query()->forPortal($request->user('portal'))->contactable()
            ->with('lab:id,name')->where('request_type', 'analysis_request')
            ->whereNotNull('extra_data->intake_approval->revision')->findOrFail($id);
    }

    /** @return array{reference:string,lab:string,product:string,total:int,edition:string,rows:list<array<string,mixed>>} */
    private function printable(CustomerRequest $ticket): array
    {
        $review = $this->intake->approvedForDelivery($ticket);
        $rows = $ticket->intakeRows();
        $available = [];
        foreach ($rows as $index => $row) {
            if ($row['received']) {
                continue;
            }
            $available[] = [
                'position' => $index + 1,
                'name' => filled($row['sample_name'] ?? null) ? $row['sample_name'] : $review['scope']['product_name'],
                'lot' => $row['lot'] ?? null, 'quantity' => $row['quantity'] ?? null,
                'code' => $this->labels->code($ticket, $index),
            ];
        }
        if (! $available) {
            throw ValidationException::withMessages(['labels' => 'Todas as amostras deste pedido já foram recebidas.']);
        }

        return [
            'reference' => $ticket->reference ?: 'REQ-'.$ticket->id,
            'lab' => $ticket->lab->name,
            'product' => $review['scope']['product_name'],
            'total' => count($rows),
            'edition' => hash('sha256', $this->labels->edition($ticket).'|'.implode(',', array_column($available, 'position'))),
            'rows' => $available,
        ];
    }

    public function index(Request $request, int $id): InertiaResponse
    {
        $ticket = $this->ticket($request, $id);
        try {
            $sheet = $this->printable($ticket);
        } catch (ValidationException $exception) {
            $blocker = collect($exception->errors())->flatten()->first();
        }

        return Inertia::render('ClientPortal/Requests/Labels', [
            'requestId' => $id,
            'sheet' => $sheet ?? null, 'blocker' => $blocker ?? null,
            'formats' => PortalSampleLabelPdf::FORMATS, 'perSheet' => PortalSampleLabelPdf::PER_SHEET,
        ]);
    }

    public function pdf(PrintSampleLabelsRequest $request, int $id, PortalSampleLabelPdf $pdf): Response
    {
        try {
            $sheet = $this->printable($this->ticket($request, $id));
            $selection = $request->validated('rows');
            if ($selection !== null) {
                $sheet['rows'] = collect($sheet['rows'])->whereIn('position', $selection)->values()->all();
            }
            if (($selection !== null && count($selection) !== count($sheet['rows']))
                || $request->validated('edition', $sheet['edition']) !== $sheet['edition']) {
                throw ValidationException::withMessages(['labels' => 'A entrega ou a aprovação mudou. Actualize a selecção antes de imprimir.']);
            }
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('portal.requests.labels', $id));
        }

        $bytes = $pdf->render($sheet, $request->validated('format', 'A4'), $request->integer('start', 1));

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="etiquetas-pedido-'.$id.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
