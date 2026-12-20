<?php

namespace App\Http\Controllers;

use App\Exports\EnvironmentalConditionsExport;
use App\Http\Requests\EnvironmentalConditionFilterRequest;
use App\Http\Requests\SaveEnvironmentalCondition;
use App\Models\EnvironmentalCondition;
use App\Models\ISOActivityLog;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Support\EnvironmentalMonitoring;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EnvironmentalConditionController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly EnvironmentalMonitoring $monitoring,
    ) {}

    public function index(EnvironmentalConditionFilterRequest $request): Response
    {
        $labId = $this->laboratoryAccess->activeLabId();
        $filters = $request->validated();
        $period = (int) ($filters['period'] ?? 30);
        $stats = EnvironmentalCondition::query()->where('lab_id', $labId)->toBase()->selectRaw(<<<'SQL'
            COUNT(*) AS total,
            COUNT(*) FILTER (WHERE status = 'critical') AS critical,
            COUNT(*) FILTER (WHERE status = 'within_limits') AS within_limits,
            COUNT(*) FILTER (WHERE status = 'pending') AS pending,
            COUNT(*) FILTER (WHERE recorded_at::date = ?) AS today
            SQL, [today()->toDateString()])->first();

        $conditions = $this->monitoring->query($labId, $filters)->with(['recordedBy:id,name', 'history.causer:id,name'])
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
            'areas' => $this->monitoring->areas($labId, $period),
            'period' => $period,
            'contextLabId' => $labId,
            'canSign' => ! $request->session()->has('impersonate'),
        ]);
    }

    public function export(EnvironmentalConditionFilterRequest $request): BinaryFileResponse
    {
        $response = Excel::download(
            new EnvironmentalConditionsExport($this->laboratoryAccess->activeLabId(), $request->validated()),
            'condicoes_ambientais_'.now()->format('Y_m_d_His').'.xlsx',
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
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
