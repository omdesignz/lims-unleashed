<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveEnvironmentalCondition;
use App\Models\EnvironmentalCondition;
use App\Models\ISOActivityLog;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EnvironmentalConditionController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $laboratoryAccess) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('view_temperatures'), 403);
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:critical,pending,within_limits,archived'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $status = $filters['status'] ?? null;
        $term = $filters['search'] ?? '';
        $register = EnvironmentalCondition::query()->where('lab_id', $labId);
        $stats = (clone $register)->toBase()->selectRaw(<<<'SQL'
            COUNT(*) AS total,
            COUNT(*) FILTER (WHERE status = 'critical') AS critical,
            COUNT(*) FILTER (WHERE status = 'within_limits') AS within_limits,
            COUNT(*) FILTER (WHERE status = 'pending') AS pending,
            COUNT(*) FILTER (WHERE recorded_at::date = ?) AS today
            SQL, [today()->toDateString()])->first();

        $conditions = $register->with(['recordedBy:id,name', 'history.causer:id,name'])
            ->when($term !== '', fn (Builder $query) => $query->whereAny(['area', 'location', 'notes'], 'ilike', "%{$term}%"))
            ->when($status, fn (Builder $query) => $status === 'archived' ? $query->onlyTrashed() : $query->where('status', $status))
            ->latest('recorded_at')->latest('id')
            ->paginate($filters['per_page'] ?? 15)->withQueryString()
            ->through(fn (EnvironmentalCondition $record): array => [
                ...$record->attributesToArray(),
                'recorded_by' => $record->recordedBy?->name,
                'revision' => $record->revision(),
                'history' => $record->history->map(function (ISOActivityLog $event): array {
                    $before = $event->attribute_changes['old'] ?? [];
                    $after = $event->attribute_changes['attributes'] ?? [];

                    return [
                        'id' => $event->id,
                        'at' => $event->created_at,
                        'by' => $event->causer?->name,
                        'event' => $event->event,
                        'reason' => $event->properties['reason'] ?? null,
                        'changes' => $event->event === 'updated' ? collect($before)
                            ->except(['updated_at', 'deleted_at'])
                            ->filter(fn (mixed $value, string $key) => $value !== ($after[$key] ?? null))
                            ->map(fn (mixed $value, string $key): array => [$value, $after[$key] ?? null]) : [],
                    ];
                }),
            ]);

        return Inertia::render('EnvironmentalConditions/Index', [
            'conditions' => $conditions,
            'filters' => $filters,
            'stats' => $stats,
            'contextLabId' => $labId,
            'canSign' => ! $request->session()->has('impersonate'),
        ]);
    }

    public function save(SaveEnvironmentalCondition $request, LaboratoryWorkflowOwnership $ownership, ?EnvironmentalCondition $environmentalCondition = null): RedirectResponse
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $event = $request->isMethod('delete') ? 'archived' : ($environmentalCondition ? 'updated' : 'created');
        $description = match ($event) {
            'created' => 'Registou uma leitura ambiental',
            'updated' => 'Corrigiu uma leitura ambiental',
            'archived' => 'Arquivou uma leitura ambiental',
        };

        DB::transaction(function () use ($request, $ownership, $labId, $environmentalCondition, $event, $description): void {
            $actor = $ownership->eligibleUsers($labId)->sharedLock()->find($request->user()->id);
            abort_unless($actor && DB::table('lab_user')->where(['user_id' => $actor->id, 'lab_id' => $labId])->sharedLock()->first(), 403);
            $record = $environmentalCondition
                ? EnvironmentalCondition::where('lab_id', $labId)->lockForUpdate()->findOrFail($environmentalCondition->id)
                : new EnvironmentalCondition(['lab_id' => $labId, 'recorded_by_id' => $actor->id]);
            if ($record->exists && $record->revision() !== $request->validated('revision')) {
                throw ValidationException::withMessages(['revision' => 'A leitura foi alterada. Reabra a versão actual antes de continuar.']);
            }

            $before = $record->getRawOriginal();
            if ($event === 'archived') {
                abort_unless($record->delete(), 409);
            } else {
                $fields = $request->safe()->except(['revision', 'context_lab_id', 'reason']);
                if ($record->exists && $record->recorded_at->format('Y-m-d\TH:i') === $fields['recorded_at']) {
                    unset($fields['recorded_at']);
                }
                $record->fill($fields);
                $record->status = $record->evaluateStatus();
                if ($record->exists && ! $record->isDirty()) {
                    throw ValidationException::withMessages(['reason' => 'Não há alterações para guardar.']);
                }

                abort_unless($record->save(), 409);
                $record->refresh();
            }

            ISOActivityLog::recordQualityChange($record, $actor, $event, $description, $before, $request->validated('reason'));
        });

        return to_route('environmental-conditions.index')->with('success', $description.'.');
    }
}
