<?php

namespace App\Http\Controllers;

use App\Http\Requests\CalibrationStandardCertificateRequest;
use App\Http\Requests\CalibrationStandardRequest;
use App\Http\Resources\CalibrationJobResource;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Services\SampleLaboratoryAccess;
use App\Support\CalibrationReferences;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Reference standards and the certificates that tie them to higher laboratories. */
class CalibrationStandardController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_calibrations'), 403);
        $today = CarbonImmutable::today();

        return Inertia::render('Calibration/Standards/Index', [
            'standards' => CalibrationStandard::query()->where('lab_id', $this->laboratoryAccess->activeLabId())
                ->with('certificates')->orderBy('discipline')->orderBy('code')->get()
                ->map(fn (CalibrationStandard $standard): array => $this->summary($standard, $today)),
            'disciplines' => CalibrationProcedure::DISCIPLINES,
            'kinds' => CalibrationStandard::KINDS,
        ]);
    }

    public function show(Request $request, CalibrationStandard $standard): Response
    {
        $this->authorizeStandard($request, $standard, 'view_calibrations');
        $standard->load(['certificates' => fn ($query) => $query->withCount('jobs'), 'inventoryItem:id,name,code']);

        return Inertia::render('Calibration/Standards/Show', [
            'standard' => [
                ...$this->summary($standard, CarbonImmutable::today()),
                ...$standard->only(['manufacturer', 'model', 'notes', 'inventory_item_id']),
                'item' => $standard->inventoryItem ? trim($standard->inventoryItem->code.' · '.$standard->inventoryItem->name, ' ·') : null,
            ],
            'certificates' => $standard->certificates->map(fn (CalibrationStandardCertificate $certificate, int $index): array => [
                ...$certificate->only(['id', 'number', 'issuer', 'accreditation', 'coverage_factor', 'drift', 'notes']),
                'calibrated_at' => $certificate->calibrated_at->toDateString(), 'due_at' => $certificate->due_at->toDateString(),
                'values' => CalibrationReferences::values($certificate, $standard->certificates->get($index + 1)),
                'jobs' => $certificate->getAttribute('jobs_count'),
            ]),
            // Everything this standard touched: the list to go through when it turns out to be wrong.
            'jobs' => CalibrationJobResource::collection(CalibrationJob::query()->where('lab_id', $standard->lab_id)
                ->whereHas('standardCertificates', fn ($query) => $query->where('calibration_standard_id', $standard->id))
                ->with(['instrument', 'customer:id,name', 'technician:id,name', 'currentCertificate'])->latest('calibrated_at')->latest('id')->limit(200)->get())->resolve(),
            'disciplines' => CalibrationProcedure::DISCIPLINES,
            'kinds' => CalibrationStandard::KINDS,
        ]);
    }

    public function store(CalibrationStandardRequest $request): RedirectResponse
    {
        $standard = CalibrationStandard::query()->create([
            ...$request->validated(), 'lab_id' => $this->laboratoryAccess->activeLabId(), 'created_by_id' => $request->user()->id,
        ]);

        return to_route('calibration.standards.show', $standard)->with('toast', ['title' => 'Padrão registado', 'message' => 'Junte agora o certificado de calibração.']);
    }

    public function update(CalibrationStandardRequest $request, CalibrationStandard $standard): RedirectResponse
    {
        $this->authorizeStandard($request, $standard, 'manage_calibration_resources');
        $data = $request->validated();
        $standard->update([...$data, 'status_reason' => $data['status'] === 'active' ? null : $data['status_reason']]);

        return back()->with('toast', ['title' => 'Padrão actualizado', 'message' => $standard->code]);
    }

    public function destroy(Request $request, CalibrationStandard $standard): RedirectResponse
    {
        $this->authorizeStandard($request, $standard, 'manage_calibration_resources');
        if ($standard->certificates()->whereHas('jobs')->exists()) {
            return back()->withErrors(['standard' => 'Este padrão foi usado em calibrações. Retire-o de uso em vez de o apagar.']);
        }
        $standard->delete();

        return to_route('calibration.standards.index')->with('toast', ['title' => 'Padrão apagado', 'message' => $standard->code]);
    }

    public function storeCertificate(CalibrationStandardCertificateRequest $request, CalibrationStandard $standard): RedirectResponse
    {
        $this->authorizeStandard($request, $standard, 'manage_calibration_resources');
        $standard->certificates()->create([...$request->validated(), 'created_by_id' => $request->user()->id]);

        return back()->with('toast', ['title' => 'Certificado juntado', 'message' => 'O padrão passa a usar os novos valores nas calibrações a partir dessa data.']);
    }

    public function updateCertificate(CalibrationStandardCertificateRequest $request, CalibrationStandard $standard, CalibrationStandardCertificate $certificate): RedirectResponse
    {
        $this->authorizeStandard($request, $standard, 'manage_calibration_resources');
        $this->assertUnused($standard, $certificate);
        $certificate->update($request->validated());

        return back()->with('toast', ['title' => 'Certificado corrigido', 'message' => $certificate->number]);
    }

    public function destroyCertificate(Request $request, CalibrationStandard $standard, CalibrationStandardCertificate $certificate): RedirectResponse
    {
        $this->authorizeStandard($request, $standard, 'manage_calibration_resources');
        $this->assertUnused($standard, $certificate);
        $certificate->delete();

        return back()->with('toast', ['title' => 'Certificado apagado', 'message' => $certificate->number]);
    }

    /** Results already rest on a used certificate: it stays as it was. */
    private function assertUnused(CalibrationStandard $standard, CalibrationStandardCertificate $certificate): void
    {
        abort_unless((int) $certificate->calibration_standard_id === (int) $standard->id, 404);
        abort_if($certificate->jobs()->exists(), 422, 'Este certificado já foi usado em calibrações e não pode mudar.');
    }

    /** @return array<string, mixed> */
    private function summary(CalibrationStandard $standard, CarbonImmutable $today): array
    {
        $described = CalibrationReferences::describe($standard, $today);
        $nominals = array_column($described['values'], 'nominal');

        return [
            ...$described, ...$standard->only(['status', 'status_reason']),
            'range' => $nominals === [] ? null : [min($nominals), max($nominals)],
            'days_left' => $described['certificate'] === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($described['certificate']['due_at']), false),
        ];
    }

    private function authorizeStandard(Request $request, CalibrationStandard $standard, string $ability): void
    {
        abort_unless($request->user()->can($ability), 403);
        abort_unless((int) $standard->lab_id === $this->laboratoryAccess->activeLabId(), 404);
    }
}
