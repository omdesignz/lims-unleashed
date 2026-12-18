<?php

namespace App\Http\Controllers;

use App\Actions\ImportProposalTemplates;
use App\Actions\SaveProposalTemplate;
use App\Actions\SetProposalTemplateActiveStatus;
use App\Actions\SetProposalTemplatesArchived;
use App\Exports\ProposalTemplatesExport;
use App\Http\Requests\ProposalTemplateAuthoringRequest;
use App\Http\Requests\ProposalTemplateImportRequest;
use App\Http\Requests\ProposalTemplateStatusRequest;
use App\Http\Resources\VAPProposalSummaryResource;
use App\Http\Resources\VAPProposalTemplateResource;
use App\Models\VAPProposal;
use App\Models\VAPProposalTemplate;
use App\Settings\GeneralSettings;
use App\Support\ProposalTemplateImportFileReader;
use App\Support\ProposalTemplatePresetLibrary;
use App\Support\ReportStudioAssetLibrary;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ReportStudioPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as PageResponse;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VAPProposalTemplateController extends Controller
{
    public function index(Request $request): PageResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:all,active,inactive'],
            'sort' => ['nullable', 'in:created_at,name,proposals_count'],
            'report' => ['nullable', 'boolean'],
        ]);
        $usage = VAPProposal::query()
            ->select('template_id')
            ->selectRaw("count(*) as uses, count(*) filter (where status = 'ACCEPTED') as accepted")
            ->whereNotNull('template_id')
            ->groupBy('template_id');
        $query = VAPProposalTemplate::query()->leftJoinSub($usage, 'usage', 'usage.template_id', '=', 'proposal_templates.id');
        $search = $filters['search'] ?? null;
        if (filled($search)) {
            $query->whereAny(['name', 'description', 'content'], 'ilike', "%{$search}%");
        }
        if (($filters['status'] ?? 'all') !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if (($filters['category'] ?? 'all') !== 'all') {
            $query->whereRaw("coalesce(category, 'general') = ?", [$filters['category']]);
        }

        $totals = (clone $query)->selectRaw('
            count(*) as total, count(*) filter (where is_active) as active,
            coalesce(sum(usage.uses), 0)::bigint as proposals, coalesce(sum(usage.accepted), 0)::bigint as accepted
        ')->toBase()->first();
        $query->with('user:id,name')
            ->select(['id', 'name', 'description', 'user_id', 'category', 'is_active', 'created_at', 'updated_at'])
            ->selectRaw('coalesce(usage.uses, 0) as proposals_count, coalesce(usage.accepted, 0) as accepted_proposals_count');
        match ($filters['sort'] ?? 'created_at') {
            'name' => $query->orderBy('name'),
            'proposals_count' => $query->orderByDesc('proposals_count'),
            default => $query->latest(),
        };

        return Inertia::render('VAPProposalTemplates/Index', [
            'templates' => $query->orderByDesc('id')->paginate(12, total: $totals->total)->withQueryString()
                ->through(fn (VAPProposalTemplate $template): array => VAPProposalTemplateResource::make($template)->forAuthoring()->resolve($request)),
            'totals' => $totals,
            'categories' => VAPProposalTemplate::query()->distinct()->whereNotNull('category')->orderBy('category')->pluck('category'),
            'filters' => $filters,
            'presets' => ProposalTemplatePresetLibrary::summaries(),
        ]);
    }

    /** @return array<string, mixed> */
    private function editorOptions(Request $request): array
    {
        return [
            'preview' => [
                ...app(ReportStudioPdfBuilder::class)->proposalEditorPreview(app(GeneralSettings::class), $request->user()->name),
                'documentBaseCss' => view('PDFs.partials.premium-document-style')->render(),
            ],
            'variables' => VAPProposalTemplate::getPlaceholderLabels(),
            'presets' => ProposalTemplatePresetLibrary::all(),
            ...app(ReportStudioAssetLibrary::class)->editorProps(),
        ];
    }

    public function create(Request $request)
    {
        $preset = ProposalTemplatePresetLibrary::find($request->string('preset')->value());

        return Inertia::render('VAPProposalTemplates/Create', [
            'initialDraft' => $preset,
            ...$this->editorOptions($request),
        ]);
    }

    public function store(ProposalTemplateAuthoringRequest $request, SaveProposalTemplate $save): RedirectResponse
    {
        $template = $save->execute($request->user()->id, $request->templatePayload());

        return redirect()->route('vap-proposals.templates.show', $template)
            ->with('success', 'Modelo de proposta criado com sucesso.');
    }

    public function show(Request $request, VAPProposalTemplate $proposalTemplate)
    {
        $proposalTemplate->load('user:id,name')->loadCount([
            'proposals',
            'proposals as accepted_proposals_count' => fn ($query) => $query->where('status', 'ACCEPTED'),
            'proposals as pending_proposals_count' => fn ($query) => $query->active()
                ->where(fn ($dates) => $dates->whereNull('expiry_date')->orWhere('expiry_date', '>=', today())),
            'proposals as expired_proposals_count' => fn ($query) => $query->expired(),
            'proposals as rejected_proposals_count' => fn ($query) => $query->where('status', 'REJECTED'),
        ]);

        $recentProposals = $proposalTemplate->proposals()
            ->with('customer:id,name')
            ->latest()->orderByDesc('id')
            ->limit(10)
            ->get();

        return Inertia::render('VAPProposalTemplates/Show', [
            'template' => VAPProposalTemplateResource::make($proposalTemplate)->resolve($request),
            'recentProposals' => $recentProposals->map(fn (VAPProposal $proposal): array => VAPProposalSummaryResource::make($proposal)->resolve($request)),
            'variables' => VAPProposalTemplate::getPlaceholderLabels(),
        ]);
    }

    public function exportPdf(
        VAPProposalTemplate $proposalTemplate,
        ReportStudioPdfBuilder $reportStudioPdfBuilder,
        ReportStudioPdfRenderer $reportStudioPdfRenderer,
        GeneralSettings $settings
    ) {
        $proposalTemplate->load('user');

        $studioPayload = $reportStudioPdfBuilder->buildProposalTemplatePayload($proposalTemplate, $settings);
        $filename = 'proposal-template-'.str($proposalTemplate->name)->slug().'.pdf';
        $renderedPdf = $reportStudioPdfRenderer->renderDocument('proposal', $studioPayload, $filename);

        return response($renderedPdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
        ]);
    }

    public function previewDraftPdf(
        ProposalTemplateAuthoringRequest $request,
        ReportStudioPdfBuilder $reportStudioPdfBuilder,
        ReportStudioPdfRenderer $reportStudioPdfRenderer,
        GeneralSettings $settings
    ): Response {
        $validated = $request->templatePayload();
        $templateName = filled($validated['name'] ?? null)
            ? (string) $validated['name']
            : 'Pré-visualização do modelo de proposta';
        $templateContent = filled($validated['content'] ?? null)
            ? (string) $validated['content']
            : '<h1>Pré-visualização da proposta</h1><p>{lab_details}</p><p>{customer_details}</p><p>{items_table}</p><p>{summary_table}</p><p>{signature_block}</p>';

        $proposalTemplate = new VAPProposalTemplate([
            'name' => $templateName,
            'category' => $validated['category'] ?? 'general',
            'description' => $validated['description'] ?? null,
            'theme_preset' => $validated['theme_preset'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'content' => $templateContent,
            'user_id' => auth()->id(),
            'layout_schema' => $validated['layout_schema'] ?? [],
            'export_settings' => $validated['export_settings'] ?? [],
        ]);
        $proposalTemplate->setRelation('user', auth()->user());

        $studioPayload = $reportStudioPdfBuilder->buildProposalTemplatePayload($proposalTemplate, $settings);
        $filename = 'proposal-template-draft-'.str($templateName)->slug()->limit(72, '')->value().'.pdf';

        try {
            $renderedPdf = $reportStudioPdfRenderer->renderDocument('proposal', $studioPayload, $filename);
        } catch (\RuntimeException $exception) {
            abort(422, $exception->getMessage());
        }

        return response($renderedPdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Report-Studio-Renderer' => $renderedPdf['renderer'],
        ]);
    }

    public function edit(Request $request, VAPProposalTemplate $proposalTemplate)
    {
        return Inertia::render('VAPProposalTemplates/Edit', [
            'template' => VAPProposalTemplateResource::make($proposalTemplate->load('user:id,name')->loadCount('proposals'))->resolve($request),
            ...$this->editorOptions($request),
        ]);
    }

    public function update(ProposalTemplateAuthoringRequest $request, VAPProposalTemplate $proposalTemplate, SaveProposalTemplate $save): RedirectResponse
    {
        $template = $save->execute($request->user()->id, $request->templatePayload(), $proposalTemplate->id);

        return redirect()->route('vap-proposals.templates.show', $template)
            ->with('success', 'Modelo de proposta actualizado com sucesso.');
    }

    public function destroy(Request $request, VAPProposalTemplate $proposalTemplate, SetProposalTemplatesArchived $archive)
    {
        $archive->execute($request->user()->id, [$proposalTemplate->id], true);

        return redirect()->route('vap-proposals.templates.index')
            ->with('success', 'Modelo de proposta eliminado com sucesso.');
    }

    public function import(ProposalTemplateImportRequest $request, ProposalTemplateImportFileReader $reader, ImportProposalTemplates $import): JsonResponse
    {
        try {
            $result = $import->execute($request->user()->id, $reader->read($request->file('template_file')));
        } catch (ValidationException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage(), 'errors' => $exception->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Modelos importados com sucesso.', 'counts' => $result]);
    }

    public function export(Request $request): BinaryFileResponse|StreamedResponse
    {
        $options = $request->validate([
            'format' => ['sometimes', 'in:xlsx,csv,json'],
            'template_id' => ['sometimes', 'integer', 'min:1', 'prohibited_unless:format,json'],
        ]);
        $format = $options['format'] ?? 'xlsx';

        if (in_array($format, ['xlsx', 'csv'], true)) {
            $writerType = $format === 'csv'
                ? \Maatwebsite\Excel\Excel::CSV
                : \Maatwebsite\Excel\Excel::XLSX;

            return Excel::download(
                new ProposalTemplatesExport,
                'modelos-proposta-'.now()->format('Y-m-d').'.'.$format,
                $writerType
            );
        }

        $query = VAPProposalTemplate::with('user:id,name');
        $rows = isset($options['template_id'])
            ? collect([$query->findOrFail($options['template_id'])])
            : $query->orderBy('id')->get();
        $templates = $rows->map(static function (VAPProposalTemplate $template): array {
            return [
                'name' => $template->name,
                'content' => $template->content,
                'category' => $template->category,
                'description' => $template->description,
                'is_active' => $template->is_active,
                'theme_preset' => $template->theme_preset,
                'layout_schema' => $template->layout_schema ?? [],
                'export_settings' => $template->export_settings ?? [],
                'created_by' => $template->user?->name,
                'created_at' => $template->created_at?->toISOString(),
            ];
        });

        $filename = isset($options['template_id'])
            ? 'modelo-proposta-'.$options['template_id'].'.json'
            : 'modelos-proposta-'.today()->toDateString().'.json';

        return response()->streamDownload(function () use ($templates) {
            echo json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }, $filename, [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toggleStatus(ProposalTemplateStatusRequest $request, VAPProposalTemplate $proposalTemplate, SetProposalTemplateActiveStatus $action): JsonResponse
    {
        $template = $action->execute((int) $request->user()->id, (int) $proposalTemplate->id, (bool) $request->validated('is_active'));
        $status = $template->is_active ? 'activado' : 'desactivado';

        return response()->json([
            'success' => true,
            'message' => "Modelo {$status} com sucesso.",
            'is_active' => $template->is_active,
        ]);
    }
}
