<?php

namespace App\Actions;

use App\Models\Complaint;
use App\Models\User;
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
            $complaint = Complaint::query()->where('lab_id', $complaint->lab_id)->lockForUpdate()->findOrFail($complaint->id);

            if (filled($data['revision'] ?? null) && ! hash_equals($complaint->revision(), $data['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Esta reclamação foi alterada entretanto. Actualize a página antes de guardar.']);
            }

            unset($data['revision']);
            $from = $complaint->status;
            $owner = $complaint->assigned_to_id;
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

            $complaint->save();
            activity()->causedBy($user)->performedOn($complaint)->withProperties([
                'complaint_reference' => $complaint->reference,
                'from' => $from,
                'status' => $complaint->status,
                'owner' => $complaint->assigned_to_id !== $owner ? ($complaint->assignedTo()->value('name') ?? 'Sem responsável') : null,
            ])->log('Atualizou uma reclamação ISO 17025');

            return $complaint;
        });
    }
}
