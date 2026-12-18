<?php

namespace App\Http\Controllers;

use App\Http\Requests\QualityRegisterRequest;
use App\Models\Department;
use App\Models\InventoryItem;
use App\Models\ISOActivityLog;
use App\Models\Parameter;
use App\Models\ResponsibilityMatrixEntry;
use App\Models\UncertaintySource;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class QualityRegisterController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access) {}

    public function index(Request $request, LaboratoryWorkflowOwnership $ownership): Response
    {
        $assignments = $request->routeIs('responsibility-matrix.*');
        $model = $assignments ? ResponsibilityMatrixEntry::class : UncertaintySource::class;
        abort_unless($request->user()->canAny($model::READ), 403);
        $labId = $this->access->activeLabId();
        $canManage = $request->user()->can($model::MANAGE) && ! $request->session()->has('impersonate');
        $records = $model::query()->where('lab_id', $labId)->with('department:id,name')->latest()->orderByDesc('id');

        if ($assignments) {
            $records->with(['responsibleUser:id,name', 'accountableUser:id,name']);
        } else {
            $records->with(['parameter:id,name,code', 'inventoryItem' => fn (BelongsTo $item) => $item
                ->where('lab_id', $labId)->select('id', 'name', 'code')]);
        }
        $props = [
            'canManage' => $canManage,
            'today' => today()->toDateString(),
            $assignments ? 'entries' : 'sources' => $records->get()->map(fn (ResponsibilityMatrixEntry|UncertaintySource $record): array => [
                ...$record->toArray(), 'revision' => $record->revision(),
            ]),
        ];
        if (! $assignments) {
            $props['sourceTypes'] = UncertaintySource::TYPES;
        }
        if ($canManage) {
            $props['departments'] = Department::query()->orderBy('name')->get(['id', 'name']);
            if ($assignments) {
                $props['users'] = $ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name'])->map->only(['id', 'name']);
            } else {
                $props['parameters'] = Parameter::query()->orderBy('name')->get(['id', 'name', 'code']);
                $props['inventoryItems'] = InventoryItem::query()->where('lab_id', $labId)->orderBy('name')->get(['id', 'name', 'code']);
            }
        }

        return Inertia::render('QMS/Register', $props);
    }

    public function save(QualityRegisterRequest $request, ?int $id = null): RedirectResponse
    {
        $model = $request->routeIs('responsibility-matrix.*') ? ResponsibilityMatrixEntry::class : UncertaintySource::class;
        $labId = $this->access->activeLabId();
        $event = $request->isMethod('delete') ? 'archived' : ($id ? 'updated' : 'created');

        DB::transaction(function () use ($request, $id, $model, $labId, $event): void {
            $record = $id === null ? new $model(['lab_id' => $labId])
                : $model::where('lab_id', $labId)->lockForUpdate()->findOrFail($id);
            if ($id !== null && $request->has('revision') && $request->validated('revision') !== $record->revision()) {
                throw ValidationException::withMessages(['revision' => 'O registo mudou entretanto. Reabra a versão actual antes de continuar.']);
            }

            $before = $record->getRawOriginal();
            if ($event === 'archived') {
                abort_unless($record->delete(), 409);
            } else {
                $record->fill($request->safe()->except(['lab_id', 'context_lab_id', 'revision']));
                if ($record->exists && ! $record->isDirty()) {
                    return;
                }
                abort_unless($record->save(), 409);
                $record->refresh();
            }

            $label = $model === ResponsibilityMatrixEntry::class ? 'uma responsabilidade' : 'uma fonte de incerteza';
            $verb = match ($event) {
                'created' => 'Registou',
                'archived' => 'Arquivou',
                'updated' => 'Actualizou',
            };
            ISOActivityLog::recordQualityChange($record, $request->user(), $event, $verb.' '.$label, $before);
        });

        return back()->with('success', $event === 'archived' ? 'Registo arquivado.' : 'Registo guardado.');
    }
}
