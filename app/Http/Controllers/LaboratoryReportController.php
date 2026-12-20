<?php

namespace App\Http\Controllers;

use App\Exports\LaboratoryReportExport;
use App\Http\Requests\ReportRequest;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\PdfResponse;
use App\Support\Reports\LaboratoryReport;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportDocument;
use App\Support\Reports\ReportPeriod;
use App\Support\SpreadsheetDownloadResponder;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The reports of the laboratory: the list, each one on screen, and the same one on paper or in a workbook. */
final class LaboratoryReportController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly ReportCatalogue $reports,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    public function index(Request $request): Response
    {
        $labId = $this->access->activeLabId();
        $user = $request->user();
        $reports = $this->reports->for($user);
        $schedules = ReportSchedule::query()->concerning($user, $labId)->with(['createdBy:id,name', 'customer:id,name'])->orderBy('next_run_on')->orderBy('id')->get();
        $names = User::query()->withTrashed()->whereKey($schedules->pluck('recipient_ids')->flatten()->unique())->pluck('name', 'id');
        $all = $this->reports->all();

        return Inertia::render('LaboratoryReports/Index', [
            'labId' => $labId,
            'reports' => $reports->map($this->described(...))->values(),
            'schedules' => $schedules->map(fn (ReportSchedule $schedule): array => [
                'id' => $schedule->id, 'report' => $schedule->report, 'title' => $all[$schedule->report]?->title() ?? $schedule->report,
                'customer' => $schedule->customer?->only(['id', 'name']), 'frequency' => $schedule->frequency, 'when' => ReportSchedule::FREQUENCIES[$schedule->frequency][0],
                'recipients' => collect($schedule->recipient_ids)->map(fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? 'Conta removida'])->all(),
                'next_run_on' => $schedule->next_run_on->toDateString(), 'last_sent_at' => $schedule->last_sent_at?->toIso8601String(), 'problem' => $schedule->last_problem,
                'created_by' => $schedule->createdBy?->name, 'mine' => $schedule->created_by_id === $user->id,
            ]),
            'customers' => $reports->contains(fn (LaboratoryReport $report): bool => $report->needsCustomer()) ? $this->reports->customers($labId) : [],
            ...$this->scheduling($labId),
        ]);
    }

    public function show(ReportRequest $request, string $report): Response
    {
        $labId = $this->access->activeLabId();
        $report = $this->reports->find($request->user(), $report);
        $scope = $request->scope($labId);
        $customers = $report->needsCustomer() ? $this->reports->customers($labId) : null;
        // Without a customer there is nothing to write yet: the page asks for one.
        $waiting = $report->needsCustomer() && $scope->customerId === null;

        return Inertia::render('LaboratoryReports/Show', [
            'labId' => $labId,
            'report' => $this->described($report),
            'period' => $scope->period->toArray(),
            'presets' => collect(ReportPeriod::PRESETS)->map(fn (string $label, string $key): array => ['value' => $key, 'label' => $label])->values(),
            'customers' => $customers, 'customerId' => $scope->customerId,
            'content' => $waiting ? null : $this->reports->run($report, $scope),
            ...$this->scheduling($labId),
        ]);
    }

    public function pdf(ReportRequest $request, string $report): HttpResponse
    {
        $document = $this->document($request, $report);

        return PdfResponse::download($document->pdf(), $document->filename('pdf'));
    }

    public function excel(ReportRequest $request, string $report): BinaryFileResponse
    {
        $labId = $this->access->activeLabId();
        $content = $this->reports->run($this->reports->find($request->user(), $report), $request->scope($labId));

        return SpreadsheetDownloadResponder::download(new LaboratoryReportExport($content, $this->laboratory($labId)), $this->documentOf($request, $content, $labId)->filename('xlsx'));
    }

    private function document(ReportRequest $request, string $report): ReportDocument
    {
        $labId = $this->access->activeLabId();

        return $this->documentOf($request, $this->reports->run($this->reports->find($request->user(), $report), $request->scope($labId)), $labId);
    }

    /** @param  array<string, mixed>  $content */
    private function documentOf(Request $request, array $content, int $labId): ReportDocument
    {
        return new ReportDocument($content, $this->laboratory($labId), $request->user()->name);
    }

    /** @return array<string, mixed> What the form that sets up a delivery offers. */
    private function scheduling(int $labId): array
    {
        return [
            'frequencies' => collect(ReportSchedule::FREQUENCIES)->map(fn (array $one, string $key): array => ['value' => $key, 'label' => $one[0]])->values(),
            'people' => $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name']),
        ];
    }

    private function laboratory(int $labId): string
    {
        return (string) VAPLab::query()->whereKey($labId)->value('name');
    }

    /** @return array{key: string, title: string, question: string, group: string, needs_customer: bool} */
    private function described(LaboratoryReport $report): array
    {
        return ['key' => $report->key(), 'title' => $report->title(), 'question' => $report->question(), 'group' => $report->group(), 'needs_customer' => $report->needsCustomer()];
    }
}
