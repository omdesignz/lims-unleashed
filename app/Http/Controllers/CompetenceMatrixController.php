<?php

namespace App\Http\Controllers;

use App\Models\PersonnelQualification;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

/** Who may do what, side by side (ISO/IEC 17025:2017, 6.2), and where only one person stands between the laboratory and a stop. */
final class CompetenceMatrixController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access, private readonly LaboratoryWorkflowOwnership $ownership) {}

    public function index(Request $request): Response
    {
        return Inertia::render('QMS/Competence', [...$this->matrix(), 'canEdit' => $request->user()->can('edit_users')]);
    }

    public function exportPdf(): HttpResponse
    {
        return PdfResponse::download(PDF::loadView('PDFs.competence-matrix', [...$this->matrix(), 'settings' => app(GeneralSettings::class)], [], ['format' => 'A4-L']),
            'matriz-de-competencias-'.now()->format('Ymd-His').'.pdf');
    }

    /** @return array{people: Collection<int, array<string, mixed>>, capabilities: Collection<int, array<string, mixed>>} */
    private function matrix(): array
    {
        $labId = $this->access->activeLabId();
        $members = $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['users.id', 'name']);
        $held = PersonnelQualification::query()->where('lab_id', $labId)->where('is_active', true)->whereIn('user_id', $members->modelKeys())
            ->with(['department:id,name', 'qualifiedBy:id,name'])->orderBy('id')->get()
            ->map(fn (PersonnelQualification $qualification): array => [...$qualification->toMonitoringArray(), 'user_id' => $qualification->user_id, 'key' => mb_strtolower(trim($qualification->capability))]);

        return [
            'people' => $members->map(fn ($person): array => ['id' => $person->id, 'name' => $person->name])->values()->toBase(),
            // The same competence may be held in more than one department; the best standing is the one that counts.
            'capabilities' => $held->groupBy('key')->map(function (Collection $rows, string $key): array {
                $holders = $rows->groupBy('user_id')->map(fn (Collection $own): array => $own->sortBy(fn (array $row): int => array_search($row['monitoring_status'], ['active', 'expiring_soon', 'expiring_critical', 'scheduled', 'expired', 'inactive'], true))->first());

                return [
                    'key' => $key, 'name' => $rows->first()['capability'], 'departments' => $rows->pluck('department.name')->filter()->unique()->sort()->values(),
                    'holders' => $holders, 'able' => $holders->whereIn('monitoring_status', ['active', 'expiring_soon', 'expiring_critical'])->count(),
                ];
            })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
        ];
    }
}
