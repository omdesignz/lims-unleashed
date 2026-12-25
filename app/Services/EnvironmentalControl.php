<?php

namespace App\Services;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalPlan;
use App\Models\InventoryItem;
use App\Models\User;
use App\Support\EquipmentStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EnvironmentalControl
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
    ) {}

    public function operator(int $user, int $lab, string $permission = 'edit_temperatures'): User
    {
        abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);
        $actor = $this->access->operator($user, $lab, $permission);
        abort_unless($actor->can('view_temperatures'), 403);

        return $actor;
    }

    /** Serialise first-time plan creation and manual readings even before a point has a row to lock. */
    public static function lockPoint(int $lab, string $area, ?string $location): string
    {
        $key = EnvironmentalPlan::pointKey($area, $location);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['environmental:'.$lab.':'.$key]);

        return $key;
    }

    public function owner(int $lab, int $id): User
    {
        $owner = $this->ownership->eligibleUsers($lab)->sharedLock()->find($id);
        if (! $owner || ! DB::table('lab_user')->where(['user_id' => $id, 'lab_id' => $lab])->sharedLock()->first()) {
            throw ValidationException::withMessages(['owner_id' => 'Escolha um membro activo deste laboratório.']);
        }

        return $owner;
    }

    public function instrument(User $actor, int $lab, int $id, ?string $revision): InventoryItem
    {
        abort_unless($actor->can('view_iequipments'), 403);
        $item = InventoryItem::forLaboratory($lab)->equipment()->with('equipmentControl')->lockForUpdate()->find($id);
        if (! $item || ($item->equipmentControl && $item->equipmentControl->lab_id !== $lab)) {
            throw ValidationException::withMessages(['equipment_id' => 'Escolha um equipamento deste laboratório.']);
        }
        $status = EquipmentStatus::summary($item);
        if (! $status['ready']) {
            throw ValidationException::withMessages(['equipment_id' => 'Equipamento indisponível. '.($status['calibration_issue'] ?: $status['label'].'.')]);
        }
        if (! hash_equals(EquipmentStatus::revision($item, $item->equipmentControl), (string) $revision)) {
            throw ValidationException::withMessages(['equipment_id' => 'O equipamento mudou. Confirme a ficha actual antes de prosseguir.']);
        }

        return $item;
    }

    /** @return array{event:int,at:string}|null */
    private static function release(InventoryItem $item): ?array
    {
        foreach (array_reverse($item->equipmentControl?->events ?? [], true) as $index => $event) {
            if ($event['operation'] === 'release') {
                return ['event' => $index + 1, 'at' => $event['at']];
            }
        }

        return null;
    }

    /** @return array{event:int,at:string}|null */
    public static function releaseAtReading(InventoryItem $item, Carbon $at): ?array
    {
        $release = self::release($item);
        if ($release && $at->lt(Carbon::parse($release['at'])->startOfMinute())) {
            throw ValidationException::withMessages(['recorded_at' => 'A leitura é anterior à última autorização de uso do instrumento.']);
        }

        return $release;
    }

    public static function instrumentIssue(EnvironmentalCondition $reading, bool $lock): ?string
    {
        if (! $reading->equipment_id) {
            return null;
        }
        $query = InventoryItem::forLaboratory($reading->lab_id)->equipment()->with('equipmentControl');
        $item = ($lock ? $query->lockForUpdate() : $query)->find($reading->equipment_id);
        if (! $item || ($item->equipmentControl && $item->equipmentControl->lab_id !== $reading->lab_id) || ! EquipmentStatus::summary($item)['ready']) {
            return 'O instrumento da última leitura está indisponível. Confirme a recuperação com um instrumento apto.';
        }
        if ((self::release($item)['event'] ?? null) !== ($reading->equipment_snapshot['release']['event'] ?? null)) {
            return 'O instrumento foi novamente autorizado após a medição. Registe uma nova leitura.';
        }

        return null;
    }
}
