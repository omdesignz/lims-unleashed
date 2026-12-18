<?php

namespace App\Http\Controllers;

use App\Actions\ListLaboratorySamples;
use App\Http\Requests\ListLaboratorySamplesRequest;
use App\Models\VAPSampleEntry;
use App\Services\InventoryCatalogueRead;
use App\Services\LabNetworkAccess;
use App\Services\LaboratoryGuide;
use App\Support\SampleDeadline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

class LaboratoryWorkbenchController extends Controller
{
    public function __invoke(
        ListLaboratorySamplesRequest $request,
        LabNetworkAccess $access,
        InventoryCatalogueRead $catalogueRead,
        LaboratoryGuide $guide,
        ListLaboratorySamples $list
    ): Response {
        $context = $access->context($request->user(), $request->session()->get('active_lab_id'));
        $lab = $context['active_lab'];
        $filters = $request->validated();
        $shared = [
            'lab' => $lab,
            'guide' => fn () => $lab && ! $request->session()->has('impersonate')
                ? Arr::except($guide->overview($request->user(), $lab['id'])['guide'], ['seen']) : null,
            'filters' => $filters,
            'stockAlerts' => $lab && $request->user()->can('view_inventory') ? $catalogueRead->stock($lab['id'], $request->user())
                ->whereHas('warehouse', fn (Builder $warehouses): Builder => $warehouses->where('lab_id', $lab['id']))
                ->lowStock()->count() : 0,
        ];
        if (! $lab || ! $request->user()->can('view_samples')) {
            return Inertia::render('LaboratoryWorkbench', $shared + ['metrics' => null, 'samples' => ['data' => []]]);
        }

        $queue = $list->execute($lab['id'], $filters, workbench: true);
        $counts = $queue['counts'];

        return Inertia::render('LaboratoryWorkbench', $shared + [
            'metrics' => [
                'waiting' => $counts['POR_INICIAR'],
                'in_progress' => $counts['EN_PROGRESO'],
                'on_hold' => $counts['EN_PAUSA'],
                'completed' => $counts['COMPLETADO'],
                'overdue' => $queue['overdue'],
            ],
            'samples' => $queue['samples']->through(fn (VAPSampleEntry $entry): array => [
                ...$entry->only(['id', 'code', 'name', 'status', 'sample_type', 'received_at', 'retention_due_at']),
                ...SampleDeadline::describe($entry),
            ]),
        ]);
    }
}
