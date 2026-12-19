<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateLaboratoryApprovalChainRequest;
use App\Models\VAPLab;
use App\Services\LaboratoryApprovalChain;
use App\Support\LaboratoryApprovalFlows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class LaboratoryApprovalChainController extends Controller
{
    /**
     * Change how many people sign the laboratory's records off: its results
     * and reports, non-conformities and procurement needs. Each flow that
     * changes is recorded in the audit trail with the choice it replaced.
     */
    public function update(UpdateLaboratoryApprovalChainRequest $request, VAPLab $lab, LaboratoryApprovalFlows $flows, LaboratoryApprovalChain $chains): RedirectResponse
    {
        $changed = DB::transaction(function () use ($request, $lab, $flows): array {
            $lab = VAPLab::query()->lockForUpdate()->findOrFail($lab->id);
            $changed = [];

            foreach ($request->validated('flows') as $flow => $levels) {
                $definition = LaboratoryApprovalFlows::FLOWS[$flow];
                $previous = $flows->current($lab, $flow);
                $chosen = $definition['enum']::from((int) $levels);
                if ($previous === $chosen) {
                    continue;
                }

                $lab->forceFill([$definition['column'] => $chosen->value])->save();
                $changed[] = $chosen->label();

                activity()
                    ->causedBy($request->user())
                    ->performedOn($lab)
                    ->event('approval_flow_changed')
                    ->withProperties(['flow' => $flow])
                    ->withChanges([
                        'old' => [$definition['column'] => $previous->value, 'signoffs' => array_column($previous->signoffs(), 'key')],
                        'attributes' => [$definition['column'] => $chosen->value, 'signoffs' => array_column($chosen->signoffs(), 'key')],
                    ])
                    ->log($definition['title'].': '.mb_strtolower($chosen->label()).'.');
            }

            return $changed;
        });

        $chains->forget($lab->id);

        return $changed === []
            ? back()->with('toast', ['type' => 'info', 'message' => 'Os fluxos de aprovação já eram estes.'])
            : back()->with('toast', ['type' => 'success', 'message' => 'Fluxos de aprovação guardados.']);
    }
}
