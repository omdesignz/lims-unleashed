<?php

namespace App\Actions;

use App\Models\Complaint;
use App\Models\User;
use App\Services\LaboratoryWorkflowMutationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateComplaint
{
    /**
     * Records the treatment of a complaint. The first answer keeps its date, so closing an
     * answered complaint never makes the laboratory look slower; reopening it clears the date.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(User $user, Complaint $complaint, array $data): Complaint
    {
        return DB::transaction(function () use ($user, $complaint, $data): Complaint {
            $operator = app(LaboratoryWorkflowMutationAccess::class)->operator($user->id, $complaint->lab_id, 'edit_occurrences');
            abort_unless($operator->can('view_occurrences'), 403);
            $complaint = Complaint::query()->where('lab_id', $complaint->lab_id)->lockForUpdate()->findOrFail($complaint->id);

            if ($complaint->from_portal || collect($complaint->events)->where('operation', '!=', 'legacy')->isNotEmpty()
                || DB::table('complaint_links')->where('complaint_id', $complaint->id)->exists()) {
                throw ValidationException::withMessages(['status' => 'Utilize o tratamento e a revisão no dossier da reclamação.']);
            }
            if (filled($data['revision'] ?? null) && ! hash_equals($complaint->revision(), $data['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Esta reclamação foi alterada entretanto. Actualize a página antes de guardar.']);
            }

            unset($data['revision']);
            $complaint->fill($data);

            if ($complaint->status !== 'open') {
                $complaint->acknowledged_at ??= now();
            }

            $complaint->resolved_at = in_array($complaint->status, ['resolved', 'closed'], true)
                ? ($complaint->resolved_at ?? now())
                : null;

            if (! $complaint->isDirty()) {
                return $complaint;
            }

            $complaint->closed_at = $complaint->status === 'closed' ? ($complaint->closed_at ?? now()) : null;
            $complaint->record($operator, 'legacy');

            return $complaint;
        });
    }
}
