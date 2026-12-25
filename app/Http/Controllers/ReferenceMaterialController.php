<?php

namespace App\Http\Controllers;

use App\Actions\ManageReferenceMaterial;
use App\Http\Requests\ReviewMaterialCertificateRequest;
use App\Http\Requests\SubmitMaterialCertificateRequest;
use App\Models\ReferenceMaterialCertificate;
use App\Models\VAPLab;
use App\Services\InventoryLotRegister;
use App\Services\NonConformityEvidence;
use App\Services\ReferenceMaterialIntake;
use App\Services\ReferenceMaterialRegister;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReferenceMaterialController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function index(Request $request, ReferenceMaterialRegister $register): Response
    {
        $filters = $request->validate([
            'state' => ['nullable', 'in:active,all,empty,missing,pending,held,released,soon,expired'],
            'warehouse' => ['nullable', 'integer', 'min:1'], 'item' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        return Inertia::render('VAPInventory/ReferenceMaterials', $register->index(
            $this->access->activeLabId(), $request->user(), $filters
        ));
    }

    public function intake(Request $request, ReferenceMaterialIntake $intake): JsonResponse
    {
        $lab = $this->access->activeLabId();
        $values = $request->validate([
            'context_lab_id' => ['required', 'integer', Rule::in([$lab])],
            'kind' => ['required', 'in:order,lot,loose'], 'search' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json($intake->choices($lab, $request->user(), $values['kind'], $values['search'] ?? ''))
            ->header('Cache-Control', 'no-store, private');
    }

    public function submit(SubmitMaterialCertificateRequest $request, int $batch, ManageReferenceMaterial $action): RedirectResponse
    {
        $action->submit($this->access->activeLabId(), $request->user()->id, $batch, $request->validated('revision'), $request->values());

        return to_route('vap-inventory.lots.show', $batch)->with('success', 'Documento enviado para verificação. O lote mantém-se em quarentena.');
    }

    public function review(ReviewMaterialCertificateRequest $request, int $batch, int $certificate, ManageReferenceMaterial $action): RedirectResponse
    {
        $action->review($this->access->activeLabId(), $request->user()->id, $batch, $certificate, $request->validated('revision'), $request->values());

        return to_route('vap-inventory.lots.show', $batch)->with('success', match ($request->validated('decision')) {
            'approved' => $request->boolean('release') ? 'Certificado verificado e lote libertado.' : 'Certificado verificado. A libertação do lote está pendente.',
            'returned' => 'Documento devolvido para correcção. A versão foi conservada.',
            'withdrawn' => 'Certificado retirado. Utilização suspensa e controlos afectados sinalizados.',
        });
    }

    public function record(Request $request, int $batch, InventoryLotRegister $lots, GeneralSettings $settings): HttpResponse
    {
        $lab = $this->access->activeLabId();
        $detail = $lots->detail($lab, $request->user(), $batch);
        abort_unless($detail['material'], 404);
        $report = PDF::loadView('PDFs.reference-material', [
            ...$detail, 'settings' => $settings, 'laboratory' => VAPLab::whereKey($lab)->value('name'),
            'issuedBy' => $request->user()->name,
        ], [], ['format' => 'A4']);

        return PdfResponse::download($report, 'MR-'.$batch.'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function file(Request $request, int $batch, int $certificate, int $media, InventoryLotRegister $lots, NonConformityEvidence $files): StreamedResponse
    {
        $lab = $this->access->activeLabId();
        $lots->visible($lab, $request->user())->where('is_reference_material', true)->findOrFail($batch);
        $record = ReferenceMaterialCertificate::where('lab_id', $lab)->where('batch_id', $batch)->findOrFail($certificate);

        return $files->download($record, collect($record->files), $media);
    }
}
