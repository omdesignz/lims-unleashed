<?php

namespace App\Actions;

use App\Models\VAPNonConformity;
use App\Services\LaboratoryWorkflowMutationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives an open non-conformity an owner, a deadline and a priority without opening
 * the whole dossier. It writes through the same authoring path, so the history,
 * ownership and permission checks are the ones of a full edit.
 */
class TriageNonConformity
{
    private const AUTHORED = [
        'department_id', 'nc_number', 'title', 'description', 'category', 'sample_id', 'test_method', 'equipment_id',
        'batch_number', 'reported_by', 'occurrence_area', 'root_cause', 'corrective_actions', 'preventive_actions', 'comments',
    ];

    public function __construct(private readonly SaveNonConformity $save, private readonly LaboratoryWorkflowMutationAccess $access) {}

    /** @param array{workflow_revision: int, assigned_to_id: int, due_date: string, severity: string, status: string} $data */
    public function execute(int $userId, int $labId, int $recordId, array $data): VAPNonConformity
    {
        return DB::transaction(function () use ($userId, $labId, $recordId, $data): VAPNonConformity {
            $this->access->operator($userId, $labId, 'edit_occurrences');
            $record = VAPNonConformity::where('lab_id', $labId)->lockForUpdate()->findOrFail($recordId);
            abort_unless($record->workflow_revision === (int) $data['workflow_revision'], 409, 'O dossier foi alterado. Actualize a página antes de continuar.');

            if (! in_array($record->status, ['opened', 'in_progress'], true)) {
                throw ValidationException::withMessages(['status' => 'Só é possível atribuir não conformidades em aberto.']);
            }

            return $this->save->execute($userId, $labId, [
                ...$record->only(self::AUTHORED),
                'workflow_revision' => $data['workflow_revision'],
                'reported_at' => $record->reported_at->format('Y-m-d H:i:s'),
                'assigned_to_id' => $data['assigned_to_id'],
                'due_date' => $data['due_date'],
                'severity' => $data['severity'],
                'status' => $data['status'],
            ], $record->id);
        }, 3);
    }
}
