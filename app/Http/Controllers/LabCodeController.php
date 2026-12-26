<?php

namespace App\Http\Controllers;

use App\Http\Requests\CommercialQuotePickerRequest;
use App\Models\CollectionProduct;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\Product;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class LabCodeController extends Controller
{
    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly SampleLaboratoryAccess $access,
    ) {}

    public function getCode(CommercialQuotePickerRequest $request): JsonResponse
    {
        $filters = $request->validated();
        if (! array_key_exists('q', $filters)) {
            return response()->json([]);
        }

        $codes = $this->ownership->labCodesForLaboratory($this->access->activeLabId())
            ->whereLike('code', '%'.addcslashes($filters['q'] ?? '', '%_\\').'%');
        if (isset($filters['warehouse_id'])) {
            $codes->whereRelation('collection', 'warehouse_id', $filters['warehouse_id']);
        }

        return response()->json($codes->orderBy('code')->orderBy('id')->limit(50)->get(['id', 'code', 'collection_id']));
    }

    public function items(CommercialQuotePickerRequest $request): JsonResponse
    {
        $labId = $this->access->activeLabId();
        $matrixPrice = $request->boolean('use_matrix_price');
        if ($request->routeIs('labcodes.getWarehouseUninvoicedProducts')) {
            $sources = $this->ownership->collectionProductsForLaboratory($labId)
                ->where('warehouse_id', $request->integer('warehouse_id'))
                ->where('invoiced', false)->whereNull('invoice_id')
                ->whereHas('product', fn (Builder $product): Builder => $product->whereNull('deleted_at'))->with('product.matrix')->orderBy('id')->get();
        } else {
            $source = $this->ownership->labCodesForLaboratory($labId)->with('collection.product.matrix')
                ->findOrFail($request->integer('code_id'))->collection;
            abort_unless($source?->product && ! $source->product->trashed(), 404);

            if ($request->routeIs('labcodes.getCodeParameters')) {
                $matrix = $source->product->matrix;
                abort_unless($matrix, 404);
                if ($matrixPrice) {
                    return response()->json([$this->line($matrix, $source->id, $matrix->fixed_price)]);
                }
                $parameters = $matrix->profiles()->with('parameters')->get()
                    ->flatMap->parameters->unique('id')->sortBy('id')->values();

                return response()->json($parameters->map(fn (Parameter $item): array => $this->line($item, $source->id, $item->price)));
            }

            $sources = collect([$source]);
        }

        return response()->json($sources->map(fn (CollectionProduct $source): array => $this->line(
            $source->product, $source->id,
            $matrixPrice ? $source->product->matrix?->price : $source->product->matrix?->fixed_price
        )));
    }

    /** @return array<string, mixed> */
    private function line(Product|Matrix|Parameter $item, int $sourceId, string|float|int|null $price): array
    {
        $tax = [
            'tax_id' => $item->tax_id,
            'charge_tax' => $item->charge_tax,
            'tax_percentage' => $item->tax_percentage,
            'exemption_id' => $item->exemption_id,
            'exemption_code' => $item->exemption_code,
            'withhold_tax' => $item->withhold_tax,
        ];

        return [
            ...$tax,
            'item_id' => [
                ...$tax,
                'value' => $item->id,
                'catalog_type' => match (true) {
                    $item instanceof Matrix => 'matrix',
                    $item instanceof Parameter => 'parameter',
                    default => 'product',
                },
                'label' => $item instanceof Matrix ? $item->description : $item->name,
                'price' => $price,
            ],
            'item_description' => $item instanceof Product ? $item->name : $item->code,
            'itemable_id' => $sourceId, 'itemable_type' => 'collectionproduct',
            'invoice_id' => null, 'unit_id' => '', 'obs' => null,
            'qty' => 1, 'unit_price' => $price, 'total' => 0, 'tax_amount' => 0,
            'discount_id' => 1, 'discount_percentage' => 0, 'discount_amount' => 0,
            'global_discount_amount' => 0, 'global_discount_percentage' => 0, 'global_discount_portion_percentage' => 0,
        ];
    }
}
