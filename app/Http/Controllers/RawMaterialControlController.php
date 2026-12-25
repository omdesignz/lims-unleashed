<?php

namespace App\Http\Controllers;

use App\Actions\RegisterRawMaterialSamples;
use App\Http\Requests\SaveRawMaterialPlanRequest;
use App\Models\InventoryItem;
use App\Models\RawMaterialPlan;
use App\Services\InventoryCatalogueAccess;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RawMaterialControlController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly LaboratoryWorkflowMutationAccess $mutationAccess,
        private readonly InventoryCatalogueAccess $catalogue,
    ) {}

    public function save(SaveRawMaterialPlanRequest $request, int $item): RedirectResponse
    {
        $plan = DB::transaction(function () use ($request, $item): RawMaterialPlan {
            $lab = $this->laboratoryAccess->activeLabId();
            $operator = $this->mutationAccess->operator($request->user()->id, $lab, 'edit_iitems');
            $material = InventoryItem::forLaboratory($lab)->with('category')->lockForUpdate()->findOrFail($item);
            $this->catalogue->authorize($operator, $material, 'edit');
            if ($material->category?->inventory_type?->value !== 'material' || $material->consumption_mode === 'reference') {
                throw ValidationException::withMessages(['active' => 'O controlo interno de lotes aplica-se a materiais. Os materiais de referência seguem a verificação do certificado.']);
            }
            $plan = RawMaterialPlan::firstOrNew(['inventory_item_id' => $material->id, 'lab_id' => $lab]);
            $previous = $plan->exists ? $plan->only(['active', 'product_id', 'customer_id', 'warehouse_id', 'profile_ids', 'material_category', 'sampling_notes']) : null;
            $values = $request->validated();
            $plan->fill([...$values, 'profile_ids' => collect($values['profile_ids'])->map(fn (mixed $id): int => (int) $id)->sort()->values()->all(),
                'updated_by_id' => $operator->id])->saveOrFail();
            activity('raw_material_control')->by($operator)->performedOn($material)->event($previous ? 'plan_updated' : 'plan_created')
                ->withProperties(['previous' => $previous, 'current' => $plan->only(array_keys($values))])
                ->log($plan->active ? 'Definiu o controlo interno de lotes.' : 'Suspendeu o controlo interno de lotes.');

            return $plan;
        });

        return back()->with('success', $plan->active
            ? 'Plano guardado. Os próximos lotes ficam em quarentena até à decisão do controlo.'
            : 'Controlo suspenso. Os lotes já em controlo mantêm a decisão pendente.');
    }

    public function register(Request $request, int $batch, RegisterRawMaterialSamples $samples): RedirectResponse
    {
        abort_unless($request->user()->can('add_samples'), 403);
        $created = $samples->execute($this->laboratoryAccess->activeLabId(), $request->user()->id, $batch);

        return back()->with([
            'success' => $created->count() === 1 ? 'Amostra '.$created->first()->code.' registada.' : 'Amostras registadas: '.$created->pluck('code')->join(', ').'.',
            'message' => 'Amostras de controlo registadas: '.$created->pluck('code')->join(', ').'.', 'type' => 'success',
        ]);
    }
}
