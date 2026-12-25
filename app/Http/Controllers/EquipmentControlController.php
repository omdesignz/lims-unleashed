<?php

namespace App\Http\Controllers;

use App\Actions\RecordEquipmentWork;
use App\Http\Requests\EquipmentWorkRequest;
use App\Models\InventoryItem;
use App\Services\EquipmentLinks;
use App\Services\EquipmentRegister;
use App\Services\NonConformityEvidence;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PDF;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EquipmentControlController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly EquipmentRegister $register,
    ) {}

    private function item(Request $request, int $id): InventoryItem
    {
        abort_unless($request->user()->can('view_iequipments'), 403);

        return InventoryItem::forLaboratory($this->access->activeLabId())->equipment()->findOrFail($id);
    }

    public function choices(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('view_iequipments'), 403);
        $values = $request->validate(['q' => ['nullable', 'string', 'max:160']]);
        $query = '%'.addcslashes(trim($values['q'] ?? ''), '%_\\').'%';
        $items = InventoryItem::forLaboratory($this->access->activeLabId())->equipment()->with('equipmentControl')
            ->where(fn (Builder $q) => $q->whereLike('name', $query)->orWhereLike('code', $query)
                ->orWhereLike('internal_code', $query)->orWhereLike('serial_number', $query))
            ->orderBy('name')->orderBy('id')->limit(30)->get()
            ->filter(fn (InventoryItem $item): bool => ! $item->equipmentControl || $item->equipmentControl->lab_id === (int) $item->lab_id)
            ->map(EquipmentLinks::option(...))->values();

        return response()->json($items)->header('Cache-Control', 'private, no-store');
    }

    public function work(EquipmentWorkRequest $request, int $item, RecordEquipmentWork $work): RedirectResponse
    {
        $message = $work->execute($request->user()->id, $this->access->activeLabId(), $item, $request->validated('revision'), $request->values());

        return back()->with('success', $message);
    }

    public function evidence(Request $request, int $item, int $media, NonConformityEvidence $files): StreamedResponse
    {
        $record = $this->item($request, $item);
        $control = $record->equipmentControl;
        abort_unless($control && $control->lab_id === (int) $record->lab_id, 404);
        $manifest = $this->register->events($control, $request->user())->flatMap(fn (array $event): array => $event['files']);

        return $files->download($control, $manifest, $media);
    }

    public function pdf(Request $request, int $item, GeneralSettings $settings): Response
    {
        $instrument = $this->item($request, $item);
        $record = $this->register->detail($instrument, $request->user(), true);
        $report = PDF::loadView('PDFs.equipment-record', [
            'item' => $instrument, 'record' => $record, 'laboratory' => $instrument->lab->name,
            'settings' => $settings, 'issued_by' => $request->user()->name,
        ], [], ['format' => 'A4']);

        return PdfResponse::download($report, $record['reference'].'-'.today()->toDateString().'.pdf')->header('Cache-Control', 'private, no-store');
    }
}
