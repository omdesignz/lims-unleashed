<?php

namespace App\Http\Controllers;

use App\Actions\ControlInventoryLot;
use App\Http\Requests\ControlInventoryLotRequest;
use App\Http\Requests\RegisterInventoryLotRequest;
use App\Models\InventoryBatch;
use App\Models\ReferenceMaterialCertificate;
use App\Services\InventoryAvailability;
use App\Services\InventoryLotRegister;
use App\Services\ReagentRegister;
use App\Services\SampleLaboratoryAccess;
use App\Support\PdfResponse;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;

class InventoryBatchController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function index(Request $request, InventoryLotRegister $lots): InertiaResponse
    {
        $workspace = $request->routeIs('vap-inventory.reagents.index');
        $filters = $request->validate([
            'state' => ['nullable', 'in:active,all,held,expired,soon,undated,empty'],
            'warehouse' => ['nullable', 'integer', 'min:1'], 'item' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:255'],
            'origin' => ['nullable', 'in:prepared,awaiting,opened'],
            'reagents' => ['nullable', 'boolean'], 'category' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($workspace) {
            $filters['reagents'] = true;
        }

        return Inertia::render('VAPInventory/Lots', [
            ...$lots->index($this->laboratoryAccess->activeLabId(), $request->user(), $filters, $workspace),
            'workspace' => $workspace,
            'canPrepare' => ReagentRegister::canPrepare($request->user()),
            'canReadReagents' => ReagentRegister::readable($request->user()),
        ]);
    }

    public function show(Request $request, int $batch, InventoryLotRegister $lots): InertiaResponse
    {
        return Inertia::render('VAPInventory/Lot', [
            ...$lots->detail($this->laboratoryAccess->activeLabId(), $request->user(), $batch),
            'identifyMaterial' => $request->boolean('identify_material'),
            'materialVersion' => $request->integer('material_version') ?: null,
        ]);
    }

    public function register(RegisterInventoryLotRequest $request, int $position, ControlInventoryLot $control): RedirectResponse
    {
        $batch = $control->register($this->laboratoryAccess->activeLabId(), $request->user()->id, $position, $request->validated());

        return to_route('vap-inventory.lots.show', $batch->id)->with('success', 'Lote identificado. O saldo físico mantém-se.');
    }

    public function control(ControlInventoryLotRequest $request, int $batch, ControlInventoryLot $control): RedirectResponse
    {
        $case = $control->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $batch, $request->validated());
        if ($case) {
            return to_route('vap_non_conformities.show', $case)->with('success', 'Não conformidade aberta. Utilização do lote suspensa.');
        }

        return to_route('vap-inventory.lots.show', $batch)->with('success', 'Decisão registada no histórico do lote.');
    }

    public function lookup(string $id): JsonResponse
    {
        $cleanId = str_starts_with($id, 'BATCH:') ? substr($id, 6) : $id;
        abort_unless(ctype_digit($cleanId), 404);

        $batch = $this->localBatches()->with(['inventory.item.unit', 'inventory.item.category'])->findOrFail((int) $cleanId);
        $item = $batch->inventory?->item;
        $expiry = $item ? InventoryAvailability::expiry($item, $batch) : null;

        return response()->json([
            'id' => $batch->id,
            'item_name' => $item?->name,
            'batch_number' => $batch->batch_number,
            'qty_remaining' => $batch->qty_remaining,
            'expiry_date' => $batch->expiry_date?->format('d M Y'),
            'is_expired' => $expiry !== null && $expiry < today()->toDateString(),
            'effective_expiry' => $expiry, 'release_state' => $batch->release_state,
            'issue_block' => $item ? InventoryAvailability::block($item, $batch->inventory, $batch) : 'Item indisponível.',
            'unit' => $item?->unit?->code ?? 'unidades',
            ...($batch->is_reference_material && ReagentRegister::readable(request()->user()) ? [
                'material' => true, 'certificate' => $batch->materialCertificate?->identity(),
                'opened_on' => $batch->opened_on?->toDateString(),
            ] : []),
            ...($item?->is_reagent && ReagentRegister::readable(request()->user()) ? [
                'opened_on' => $batch->opened_on?->toDateString(),
                'prepared' => InventoryBatch::where('lab_id', $batch->lab_id)->whereKey($batch->originId())->whereNotNull('preparation_request_id')->exists(),
            ] : []),
        ]);
    }

    public function printBatchLabels(Request $request): Response
    {
        $numbers = $request->query('ids');
        abort_unless(is_string($numbers) && preg_match('/^[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,99}$/D', $numbers), 422);
        $ids = collect(explode(',', $numbers))->unique()->values();

        $format = $request->query('format', 'compact');
        $count = $request->query('copies', '1');
        abort_unless(in_array($format, ['compact', 'reagent', 'material'], true)
            && is_string($count) && preg_match('/^[1-9][0-9]?$/D', $count) && (int) $count <= 50 && $ids->count() * (int) $count <= 100, 422);
        $reagent = $format !== 'compact';
        abort_if($reagent && ! ReagentRegister::readable($request->user()), 403);

        $query = $this->localBatches();
        if ($format === 'material') {
            $query->where('is_reference_material', true);
        } elseif ($reagent) {
            $query->whereHas('inventory.item', fn (EloquentBuilder $items) => $items->reagents()
                ->whereHas('category', fn (EloquentBuilder $categories) => $categories->where('inventory_type', 'material')));
        }
        $batches = $query->with('inventory.item.category')->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($batches->count() === $ids->count(), 404);

        $batches = $ids->map(fn (string $id): InventoryBatch => $batches[$id]);
        $roots = $reagent ? InventoryBatch::where('lab_id', $this->laboratoryAccess->activeLabId())->with('materialCertificate')
            ->whereKey($batches->map(fn (InventoryBatch $lot): int => $lot->originId()))->get()->keyBy('id') : collect();
        foreach ($batches as $batch) {
            $item = $batch->inventory->item;
            $batch->effective_expiry = InventoryAvailability::expiry($item, $batch);
            $batch->blocked = InventoryAvailability::block($item, $batch->inventory, $batch) !== null || (float) $batch->qty_remaining <= 0
                || ($item->is_reagent && ! $batch->effective_expiry);
            if ($reagent) {
                $root = $roots->get($batch->originId());
                abort_unless($root, 404);
                $document = $root->materialCertificate;
                $batch->label_source = [
                    'material' => $root->is_reference_material, 'kind' => $document?->kind,
                    'review' => $document && $document->decision !== 'approved' ? ReferenceMaterialCertificate::DECISIONS[$document->decision] : null,
                    'date' => $root->received_date?->format('d/m/Y'), 'prepared' => (bool) $root->preparation,
                    'operator' => $document?->producer ?? $root->preparation['operator'] ?? null,
                    'storage' => $document?->storage ?? $root->preparation['storage'] ?? null,
                    'reference' => $document ? $document->number.' v'.$document->version : ($root->preparation['reference'] ?? null),
                ];
            }
            $batch->qr_code = (new PngWriter)->write(new QrCode(
                data: 'BATCH:'.$batch->id,
                size: 210,
                margin: 40,
            ))->getDataUri();
        }

        $labels = $batches->flatMap(fn (InventoryBatch $batch): array => array_fill(0, (int) $count, $batch));
        $pdf = PDF::loadView($reagent ? 'reports.labels.reagents' : 'reports.labels.batch_sheet', ['batches' => $labels], [], [
            'format' => $reagent ? [75, 40] : [50, 25],
            'margin_top' => 1.5, 'margin_bottom' => 1, 'margin_left' => 1.5, 'margin_right' => 1,
        ]);

        return PdfResponse::inline($pdf, match ($format) {
            'material' => 'materiais-referencia.pdf', 'reagent' => 'reagentes.pdf', default => 'lotes.pdf',
        });
    }

    public function handleMobileAction(): never
    {
        abort(410, 'Use the controlled stock and reagent workflows.');
    }

    public function performAudit(): never
    {
        abort(410, 'Use the controlled stock adjustment workflow.');
    }

    private function localBatches(): EloquentBuilder
    {
        $lab = $this->laboratoryAccess->activeLabId();

        return InventoryBatch::where('lab_id', $lab)
            ->whereHas('inventory', fn (EloquentBuilder $stock) => $stock->forLaboratory($lab)
                ->whereHas('item', fn (EloquentBuilder $item) => $item->where('lab_id', $lab))
                ->whereHas('warehouse', fn (EloquentBuilder $warehouse) => $warehouse->where('lab_id', $lab)));
    }
}
