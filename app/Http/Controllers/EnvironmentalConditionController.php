<?php

namespace App\Http\Controllers;

use App\Actions\RecordEnvironmentalReading;
use App\Actions\SaveEnvironmentalPlan;
use App\Exports\EnvironmentalConditionsExport;
use App\Http\Requests\EnvironmentalConditionFilterRequest;
use App\Http\Requests\EnvironmentalPlanRequest;
use App\Http\Requests\SaveEnvironmentalCondition;
use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\ISOActivityLog;
use App\Services\EnvironmentalWorkspace;
use App\Services\EquipmentLinks;
use App\Services\SampleLaboratoryAccess;
use App\Support\EnvironmentalMonitoring;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EnvironmentalConditionController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly EnvironmentalMonitoring $monitoring,
        private readonly EnvironmentalWorkspace $workspace,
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
            COUNT(*) FILTER (WHERE status NOT IN ('within_limits', 'critical')) AS pending,
            COUNT(*) FILTER (WHERE recorded_at::date = ?) AS today
            SQL, [today()->toDateString()])->first();

        $conditions = $this->monitoring->query($labId, $filters)->with(['recordedBy:id,name', 'history.causer:id,name', 'deviation.owner:id,name'])
            ->latest('recorded_at')->latest('id')
            ->paginate($filters['per_page'] ?? 15)->withQueryString();
        $ids = $conditions->getCollection()->modelKeys();
        $protected = array_flip([
            ...EquipmentLinks::linkedIds($labId, 'environmental_condition', $ids),
            ...EnvironmentalDeviation::recoveryIds($labId, $ids),
            ...EnvironmentalCondition::where('lab_id', $labId)->whereIn('follow_up_id', $ids)->pluck('follow_up_id')->all(),
        ]);
        $conditions->through(fn (EnvironmentalCondition $record): array => [
            ...$this->workspace->reading($request->user(), $record),
            'protected' => (bool) $record->deviation || (bool) $record->follow_up_id || isset($protected[$record->id]),
            'follow_up' => $record->status === 'critical' ? $record->deviation?->state ?? 'open' : null,
            'owner' => $record->deviation?->owner?->name,
            'due_on' => $record->deviation?->due_on?->toDateString(),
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
                        ->except(['updated_at', 'deleted_at', 'equipment_snapshot', 'equipment_id'])
                        ->filter(fn (mixed $value, string $key) => $value !== ($after[$key] ?? null))
                        ->map(fn (mixed $value, string $key): array => [$value, $after[$key] ?? null]) : [],
                ];
            }),
        ]);

        return Inertia::render('EnvironmentalConditions/Index', [
            'conditions' => $conditions,
            'filters' => $filters,
            'stats' => $stats,
            'areas' => fn () => $this->monitoring->areas($labId, $period),
            'plans' => fn () => $this->workspace->plans($request->user(), $labId, $request->integer('plan_id') ?: null),
            'deviations' => fn () => $this->workspace->queue($labId),
            'team' => fn () => $this->workspace->team($request->user(), $labId),
            'period' => $period,
            'contextLabId' => $labId,
            'canSign' => ! $request->session()->has('impersonate'),
        ]);
    }

    public function export(EnvironmentalConditionFilterRequest $request): BinaryFileResponse
    {
        $response = Excel::download(
            new EnvironmentalConditionsExport($this->laboratoryAccess->activeLabId(), $request->validated(),
                $request->user()->can('view_iequipments'), $request->user()->can('view_occurrences')),
            'condicoes_ambientais_'.now()->format('Y_m_d_His').'.xlsx',
        );
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function plan(EnvironmentalPlanRequest $request, SaveEnvironmentalPlan $save, ?int $plan = null): RedirectResponse
    {
        $point = $save->execute($request->user()->id, $this->laboratoryAccess->activeLabId(), $plan, $request->validated());

        return to_route('environmental-conditions.index', ['plan_id' => $point->id])->with('success', 'Plano de monitorização guardado.');
    }

    public function save(SaveEnvironmentalCondition $request, RecordEnvironmentalReading $save, ?EnvironmentalCondition $environmentalCondition = null): RedirectResponse
    {
        $event = $request->isMethod('delete') ? 'archived' : ($environmentalCondition ? 'updated' : 'created');
        $record = $save->execute($request->user()->id, $this->laboratoryAccess->activeLabId(), $environmentalCondition?->id, $event, $request->validated());
        $message = match ($event) {
            'archived' => 'Leitura arquivada.',
            'updated' => 'Leitura corrigida.',
            default => 'Leitura registada.',
        };
        if ($request->hasHeader('X-Inertia') && $event !== 'archived' && $record->status === 'critical') {
            return to_route('environmental-conditions.deviations.show', $record->id)->with('warning', $message.' Há um desvio por tratar.');
        }

        if ($returnTo = $request->validated('follow_up_id')) {
            return to_route('environmental-conditions.deviations.show', $returnTo)->with('success', $message.' Consulte a avaliação da recuperação.');
        }

        if ($request->validated('round_due_at')) {
            return to_route('environmental-conditions.index')->with('success', $message.' '.$record->area.($record->location ? ' · '.$record->location : ''));
        }

        return to_route('environmental-conditions.index', $record->plan_id ? ['plan_id' => $record->plan_id] : [])->with('success', $message);
    }
}
