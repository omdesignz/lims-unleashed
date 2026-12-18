<?php

namespace App\Http\Controllers;

use App\Actions\SaveTradeCertificate;
use App\Actions\SetBillingDocumentsArchived;
use App\Http\Requests\SetBillingDocumentsArchivedRequest;
use App\Http\Requests\TradeCertificateRequest;
use App\Http\Resources\ExportCertificateResource;
use App\Http\Resources\ImportCertificateResource;
use App\Models\ExportCertificate;
use App\Models\ImportCertificate;
use App\Settings\GeneralSettings;
use App\Support\ReportStudioPdfBuilder;
use App\Support\ReportStudioPdfRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class TradeCertificateController extends Controller
{
    private function records(Request $request): Builder
    {
        $import = $request->routeIs('importcertificates.*');
        $model = $import ? ImportCertificate::class : ExportCertificate::class;
        $permission = $request->routeIs('*.edit') ? 'edit_' : 'view_';
        abort_unless($request->user()->can($permission.$model::MENU_NAME) && $request->attributes->get('proposal_laboratory_id'), 403);

        return $model::query()->with(['exporter', 'exporter_warehouse', 'user', ...($import
            ? ['destination_country', 'trans', 'currency', 'importer', 'importer_warehouse']
            : ['country_destination', 'country_origin', 'trans_type'])]);
    }

    public function index(Request $request): Page
    {
        $query = $this->records($request);
        $import = $query->getModel() instanceof ImportCertificate;
        $party = $import ? 'importer' : 'exporter';
        $resource = $import ? ImportCertificateResource::class : ExportCertificateResource::class;
        $search = $request->string('search')->trim()->toString();
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search, $party): void {
                $query->whereLike('cert_no', "%{$search}%")
                    ->orWhereHas($party, fn (Builder $customer) => $customer->whereLike('name', "%{$search}%"));
            });
        }
        if ($request->input('filter') === 'trashed') {
            $query->onlyTrashed();
        }
        $fields = [
            ['name' => 'Certificado', 'value' => 'cert_no'],
            ['name' => 'Emissão', 'value' => 'date'],
            ['name' => $import ? 'Importador' : 'Exportador', 'value' => $party],
        ];
        if (! $import) {
            $fields[] = ['name' => 'Percurso', 'value' => 'country_origin'];
        }
        $fields[] = ['name' => 'Responsável', 'value' => 'authorized_personnel'];

        return Inertia::render($import ? 'ImportCertificates/Index' : 'ExportCertificates/Index', [
            'record' => $resource::collection($query->latest()->orderByDesc('id')->paginate(10)->withQueryString()),
            'model' => $query->getModel()::MENU_NAME,
            'fields' => $fields,
            'query' => $request->only(['search', 'filter']),
        ]);
    }

    public function create(Request $request): Page
    {
        $import = $request->routeIs('importcertificates.*');
        abort_unless($request->user()->can($import ? 'add_import_certificates' : 'add_export_certificates'), 403);

        return Inertia::render($import ? 'ImportCertificates/Create' : 'ExportCertificates/Create');
    }

    public function store(TradeCertificateRequest $request, SaveTradeCertificate $action): RedirectResponse
    {
        $action->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), $request->kind(), $request);

        return $this->feedback('created');
    }

    public function edit(Request $request, int $id): Page
    {
        return $this->detail($request, $id, 'Edit');
    }

    public function show(Request $request, int $id): Page
    {
        return $this->detail($request, $id, 'Show');
    }

    private function detail(Request $request, int $id, string $page): Page
    {
        $record = $this->records($request)->with('items.product')->findOrFail($id);
        $import = $record instanceof ImportCertificate;

        return Inertia::render(($import ? 'ImportCertificates/' : 'ExportCertificates/').$page, [
            'record' => $import ? ImportCertificateResource::make($record) : ExportCertificateResource::make($record),
        ]);
    }

    public function update(TradeCertificateRequest $request, int $id, SaveTradeCertificate $action): RedirectResponse
    {
        $action->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), $request->kind(), $request, $id);

        return $this->feedback('updated');
    }

    public function destroy(SetBillingDocumentsArchivedRequest $request, SetBillingDocumentsArchived $action): RedirectResponse
    {
        return $this->archive($request, $action, true);
    }

    public function restore(SetBillingDocumentsArchivedRequest $request, SetBillingDocumentsArchived $action): RedirectResponse
    {
        return $this->archive($request, $action, false);
    }

    private function archive(SetBillingDocumentsArchivedRequest $request, SetBillingDocumentsArchived $action, bool $archive): RedirectResponse
    {
        $model = $request->routeIs('importcertificates.*') ? ImportCertificate::class : ExportCertificate::class;
        $action->execute($request->user()->id, (int) $request->attributes->get('proposal_laboratory_id'), $model, $request->validated('recordIds'), $archive);

        return $this->feedback($archive ? 'deleted' : 'restored');
    }

    private function feedback(string $status): RedirectResponse
    {
        return back()->with('toast', [
            'title' => trans('gestlab.toasts.notification'),
            'message' => trans('gestlab.toasts.record_successfully_'.$status),
        ]);
    }

    public function getCertificate(Request $request): JsonResponse
    {
        $search = $request->string('q')->trim()->toString();
        $rows = $this->records($request)->withoutEagerLoads()
            ->when($search !== '', fn (Builder $query) => $query->whereLike('cert_no', "%{$search}%"))
            ->latest('id')->limit(25)->get(['id', 'cert_no', 'date'])
            ->map(fn (ImportCertificate|ExportCertificate $record): array => [
                'id' => $record->id, 'value' => $record->id, 'label' => $record->cert_no,
                'cert_no' => $record->cert_no, 'date' => $record->date,
            ]);

        return response()->json($rows);
    }

    public function getPDF(Request $request, ReportStudioPdfBuilder $builder, ReportStudioPdfRenderer $renderer, GeneralSettings $settings): Response
    {
        $record = $this->records($request)->with('items.product')->findOrFail($request->integer('id'));
        $import = $record instanceof ImportCertificate;
        $payload = $import ? $builder->buildImportCertificatePayload($record, $settings) : $builder->buildExportCertificatePayload($record, $settings);
        $filename = (preg_replace('~[\\\\/\x00-\x1f\x7f]+~', '-', (string) $record->cert_no) ?: 'certificado').'.pdf';
        $pdf = $renderer->renderDocument($import ? 'import_certificate' : 'export_certificate', $payload, $filename);
        $download = (bool) $request->input('q');
        $label = $import ? 'importação' : 'exportação';
        activity()->performedOn($record)->causedBy($request->user())
            ->log(($download ? 'baixou' : 'visualizou').' o certificado fitossanitário de '.$label.' n.º '.$record->cert_no);

        return response($pdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($download ? 'attachment' : 'inline', $filename, str_replace('%', '-', Str::ascii($filename))),
            'X-Report-Studio-Renderer' => $pdf['renderer'],
        ]);
    }
}
