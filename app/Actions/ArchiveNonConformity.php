<?php

namespace App\Actions;

use App\Models\AuditCheck;
use App\Models\VAPNonConformity;
use App\Services\CalibrationQualityLinks;
use App\Services\CompetenceSources;
use App\Services\ComplaintConnections;
use App\Services\DocumentQualityLinks;
use App\Services\EnvironmentalImpacts;
use App\Services\EquipmentLinks;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\ObjectiveConnections;
use App\Services\ProficiencyImpacts;
use Illuminate\Support\Facades\DB;

class ArchiveNonConformity
{
    public function __construct(private readonly LaboratoryWorkflowMutationAccess $access) {}

    public function execute(int $userId, int $labId, int $recordId, bool $restore = false): void
    {
        DB::transaction(function () use ($userId, $labId, $recordId, $restore): void {
            abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
            $permission = ($restore ? 'restore' : 'delete').'_occurrences';
            $this->access->operator($userId, $labId, $permission);
            $record = VAPNonConformity::withTrashed()->where('lab_id', $labId)->lockForUpdate()->findOrFail($recordId);
            abort_if(! $restore && $record->status !== 'closed' && DB::table('inventory_batch_cases')->where('lab_id', $labId)->where('non_conformity_id', $recordId)->exists(),
                409, 'Encerre a investigação do lote antes de arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && $record->qualification_supplier_id,
                409, 'Encerre o dossier associado ao fornecedor antes de o arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && CalibrationQualityLinks::hasCase($labId, $recordId),
                409, 'Encerre o dossier associado à investigação de rastreabilidade antes de o arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && EnvironmentalImpacts::hasCase($labId, $recordId),
                409, 'Encerre o dossier associado ao desvio ambiental antes de o arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && ProficiencyImpacts::hasCase($labId, $recordId),
                409, 'Encerre o dossier associado ao ensaio de proficiência antes de o arquivar.');
            abort_if(! $restore && EquipmentLinks::pending($labId, 'non_conformity', $recordId), 409, 'Conclua os pedidos de verificação do equipamento antes de arquivar.');
            abort_if(! $restore && CompetenceSources::pending($labId, 'non_conformity', $recordId), 409, 'Conclua os pedidos de formação antes de arquivar.');
            abort_if(! $restore && DocumentQualityLinks::pending($labId, 'non_conformity', [$recordId]), 409, 'Responda aos pedidos documentais antes de arquivar.');
            abort_if(! $restore && $record->linkedToQualityControl() && $record->status !== 'closed', 409, 'Encerre o dossier de CQ antes de o arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && AuditCheck::query()->where('lab_id', $labId)->where('non_conformity_id', $recordId)->exists(),
                409, 'Encerre o dossier associado à auditoria antes de o arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && ObjectiveConnections::hasCase($record),
                409, 'Encerre o dossier associado ao objectivo antes de o arquivar.');
            abort_if(! $restore && $record->status !== 'closed' && ComplaintConnections::hasCase($record),
                409, 'Encerre o dossier associado à reclamação antes de o arquivar.');
            if ($restore && $record->trashed()) {
                abort_unless($record->restore(), 409, 'Não foi possível restaurar a não conformidade.');
            } elseif (! $restore && ! $record->trashed()) {
                abort_unless($record->delete(), 409, 'Não foi possível arquivar a não conformidade.');
            }
            $this->access->operator($userId, $labId, $permission);
        }, 3);
    }
}
