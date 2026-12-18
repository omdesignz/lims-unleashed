<?php

namespace App\Services;

use App\Enums\InventoryNeedApproval;
use App\Enums\NonConformityClosure;
use App\Enums\ResultApprovalChain;
use App\Models\VAPLab;

/**
 * Reads the approval flows a laboratory configured. A laboratory that is not
 * found keeps the full result chain, the stricter default, and the flows its
 * other records followed before they were configurable.
 */
class LaboratoryApprovalChain
{
    /** @var array<int, array{approval_levels: mixed, non_conformity_closure_steps: mixed, inventory_need_approvals: mixed}|null> */
    private array $resolved = [];

    public function __construct(private readonly SampleLaboratoryAccess $laboratory) {}

    public function forLab(?int $labId): ResultApprovalChain
    {
        return ResultApprovalChain::fromLevels($this->settings($labId)['approval_levels'] ?? null);
    }

    public function nonConformityClosure(?int $labId): NonConformityClosure
    {
        return NonConformityClosure::fromLevels($this->settings($labId)['non_conformity_closure_steps'] ?? null);
    }

    public function inventoryNeedApproval(?int $labId): InventoryNeedApproval
    {
        return InventoryNeedApproval::fromLevels($this->settings($labId)['inventory_need_approvals'] ?? null);
    }

    public function active(): ResultApprovalChain
    {
        return $this->forLab($this->laboratory->activeLabId());
    }

    public function forget(int $labId): void
    {
        unset($this->resolved[$labId]);
    }

    /** @return array{approval_levels: mixed, non_conformity_closure_steps: mixed, inventory_need_approvals: mixed}|null */
    private function settings(?int $labId): ?array
    {
        if ($labId === null) {
            return null;
        }

        if (! array_key_exists($labId, $this->resolved)) {
            $row = VAPLab::query()->whereKey($labId)->first(['approval_levels', 'non_conformity_closure_steps', 'inventory_need_approvals']);
            $this->resolved[$labId] = $row?->only(['approval_levels', 'non_conformity_closure_steps', 'inventory_need_approvals']);
        }

        return $this->resolved[$labId];
    }
}
