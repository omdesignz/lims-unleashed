<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportScheduleRequest;
use App\Models\ReportSchedule;
use App\Services\SampleLaboratoryAccess;
use App\Support\Reports\ReportCatalogue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Who set up a delivery changes it; who receives it may stop receiving it. */
final class ReportScheduleController extends Controller
{
    public function __construct(private readonly SampleLaboratoryAccess $access, private readonly ReportCatalogue $reports) {}

    public function store(ReportScheduleRequest $request): RedirectResponse
    {
        $values = $request->values($this->reports);
        ReportSchedule::query()->create([...$values, 'lab_id' => $this->access->activeLabId(), 'created_by_id' => $request->user()->id, 'next_run_on' => ReportSchedule::nextRun($values['frequency'])]);

        return back()->with('success', 'O relatório passa a chegar por e-mail.');
    }

    public function update(ReportScheduleRequest $request, int $schedule): RedirectResponse
    {
        DB::transaction(function () use ($request, $schedule): void {
            $schedule = ReportSchedule::query()->where('lab_id', $this->access->activeLabId())->where('created_by_id', $request->user()->id)->lockForUpdate()->findOrFail($schedule);
            $schedule->fill($request->values($this->reports));
            if ($schedule->isDirty('frequency')) {
                $schedule->next_run_on = ReportSchedule::nextRun($schedule->frequency);
            }
            $schedule->fill(['last_problem' => null])->save();
        });

        return back()->with('success', 'Envio guardado.');
    }

    public function destroy(Request $request, int $schedule): RedirectResponse
    {
        $user = $request->user();
        $ended = DB::transaction(function () use ($user, $schedule): bool {
            $schedule = ReportSchedule::query()->concerning($user, $this->access->activeLabId())->lockForUpdate()->findOrFail($schedule);
            $others = array_values(array_diff($schedule->recipient_ids, [$user->id]));
            if ($schedule->created_by_id === $user->id || $others === []) {
                return (bool) $schedule->delete();
            }
            $schedule->update(['recipient_ids' => $others]);

            return false;
        });

        return back()->with('success', $ended ? 'O envio terminou.' : 'Deixou de receber este relatório.');
    }
}
