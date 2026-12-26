<?php

// app/Http/Controllers/SampleDiscardController.php

namespace App\Http\Controllers;

use App\Actions\DiscardLaboratorySample;
use App\Http\Requests\VAP\StoreSampleDiscardRequest;
use App\Models\VAPSampleDiscard;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDF;

class VAPSampleDiscardController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    /**
     * Store a newly created sample discard record
     */
    public function store(StoreSampleDiscardRequest $request, DiscardLaboratorySample $action): RedirectResponse
    {
        $discard = $action->execute($this->laboratoryAccess->activeLabId(), $request->user(), $request->validated());

        return redirect()->back()->with([
            'message' => 'Descarte da amostra registado com êxito.',
            'type' => 'success',
            'discard_id' => $discard->id,
        ]);
    }

    /**
     * Generate discard certificate PDF
     */
    public function generatePdf(VAPSampleDiscard $sampleDiscard)
    {
        $sampleDiscard->load([
            'sample' => fn (BelongsTo $query) => $query->withTrashed()->with(['customer', 'lab', 'department']),
            'discardedBy',
        ]);

        $pdf = PDF::loadView('PDFs.sample-discard', [
            'discard' => $sampleDiscard,
            'settings' => app(GeneralSettings::class),
            'date' => now()->format('d/m/Y'),
            'time' => now()->format('H:i:s'),
        ]);

        $filename = "discard-certificate-{$sampleDiscard->sample->code}-".now()->format('Ymd-His').'.pdf';

        return PdfResponse::download($pdf, $filename);
    }

    /**
     * Get recent discards
     */
    public function recent(Request $request)
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:365']]);
        $days = $validated['days'] ?? 7;

        $discards = $this->laboratoryAccess->discards()->with(['sample' => fn (BelongsTo $query) => $query->withTrashed(), 'discardedBy'])
            ->recent($days)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($discard) {
                return [
                    'id' => $discard->id,
                    'sample_id' => $discard->sample_id,
                    'sample' => $discard->sample ? $discard->sample->only(['id', 'name', 'code']) : null,
                    'discard_method' => $discard->discard_method,
                    'qty' => $discard->qty,
                    'discarded_at' => $discard->discarded_at,
                    'discarded_by' => $discard->discardedBy ? $discard->discardedBy->only(['id', 'name']) : null,
                ];
            });

        return response()->json($discards);
    }

    /**
     * Get discard statistics
     */
    public function stats()
    {
        $stats = [
            'total_discards' => $this->laboratoryAccess->discards()->count(),
            'discards_this_month' => $this->laboratoryAccess->discards()->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])->count(),
            'by_method' => $this->laboratoryAccess->discards()->select('discard_method', DB::raw('count(*) as total'))
                ->groupBy('discard_method')
                ->get(),
            'by_lab' => $this->laboratoryAccess->discards()->select('lab_id', DB::raw('count(*) as total'))
                ->with('lab')
                ->groupBy('lab_id')
                ->get(),
        ];

        return response()->json($stats);
    }

    /**
     * Export discards to CSV
     */
    public function export(Request $request)
    {
        $filters = $request->validate(['start_date' => 'nullable|date', 'end_date' => 'nullable|date', 'method' => 'nullable|string|max:255']);
        $discards = $this->laboratoryAccess->discards()->with(['sample' => fn (BelongsTo $query) => $query->withTrashed(), 'discardedBy', 'lab', 'department'])
            ->when($filters['start_date'] ?? null, fn ($query, string $date) => $query->whereDate('discarded_at', '>=', $date))
            ->when($filters['end_date'] ?? null, fn ($query, string $date) => $query->whereDate('discarded_at', '<=', $date))
            ->when($filters['method'] ?? null, fn ($query, string $method) => $query->where('discard_method', $method))
            ->get();

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="eliminacoes-'.now()->format('Ymd-His').'.csv"',
        ];

        $callback = function () use ($discards) {
            $file = fopen('php://output', 'w');

            fputcsv($file, [
                'ID', 'Código da amostra', 'Amostra', 'Método de eliminação', 'Quantidade',
                'Eliminada em', 'Eliminada por', 'Laboratório', 'Departamento', 'Registada em',
            ], escape: '');

            foreach ($discards as $discard) {
                fputcsv($file, array_map(fn (mixed $value): string => preg_match('/^[\s]*[=+@\-]/u', (string) $value) ? "'".$value : (string) $value, [
                    $discard->id,
                    $discard->sample->code ?? 'N/D',
                    $discard->sample->name ?? 'N/D',
                    $discard->discard_method,
                    $discard->qty,
                    $discard->discarded_at->format('Y-m-d H:i:s'),
                    $discard->discardedBy->name ?? 'N/D',
                    $discard->lab->name ?? 'N/D',
                    $discard->department->name ?? 'N/D',
                    $discard->created_at->format('Y-m-d H:i:s'),
                ]), escape: '');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
