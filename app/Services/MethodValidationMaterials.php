<?php

namespace App\Services;

use App\Actions\ConsumeInventoryReagent;
use App\Models\InventoryBatch;
use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\ReagentConsumption;
use App\Models\ReferenceMaterialCertificate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MethodValidationMaterials
{
    public function __construct(
        private readonly InventoryLotRegister $lots,
        private readonly InventoryCatalogueRead $catalogue,
        private readonly ConsumeInventoryReagent $consume,
    ) {}

    /** @return Builder<InventoryBatch> */
    private function lots(int $lab, User $actor, string $search = ''): Builder
    {
        return $this->lots->filtered($lab, $actor, ['materials' => true, 'search' => $search])
            ->where('is_reference_material', true)->where('release_state', 'released')
            ->whereHas('materialCertificate', fn (Builder $q) => $q->where('lab_id', $lab)->where('decision', 'approved'))
            ->select('i_inventory_batches.*');
    }

    /** @return Collection<int,array<string,mixed>> */
    public function choices(int $lab, User $actor, string $search, bool $recorded): Collection
    {
        abort_unless(ReagentRegister::readable($actor), 403);
        if ($recorded) {
            $like = '%'.addcslashes(trim($search), '%_\\').'%';

            return $this->catalogue->consumptions($lab, $actor)->unreversed()
                ->whereNotNull('material_certificate_id')->whereNull('sample_entry_id')->whereNull('preparation_batch_id')
                ->where(fn (Builder $q) => $q->whereIn('batch_id', $this->lots($lab, $actor, $search)->select('i_inventory_batches.id'))
                    ->orWhereLike('project', $like)->orWhereRaw("CONCAT('#', reagent_consumption.id) ILIKE ?", [$like]))
                ->whereHas('materialCertificate', fn (Builder $q) => $q->where('decision', 'approved')->where('lab_id', $lab))
                ->with(['batch.inventory.item.unit', 'batch.inventory.warehouse', 'materialCertificate'])
                ->latest('id')->limit(30)->get()
                ->filter(fn (ReagentConsumption $use): bool => $use->batch?->release_state === 'released'
                    && $use->batch->material_certificate_id === $use->material_certificate_id && $use->batch->lab_id === $lab)
                ->map(fn (ReagentConsumption $use): array => $this->choice($use->batch, $use->materialCertificate, $use))->values();
        }
        abort_unless($actor->can('add_reagent_consumption'), 403);

        return $this->lots($lab, $actor, $search)->where('qty_remaining', '>', 0)
            ->whereDate('expiry_date', '>=', today())->whereNull('product.deleted_at')->whereNull('position.deleted_at')
            ->whereHas('inventory.warehouse', fn (Builder $q) => $q->where('lab_id', $lab))
            ->with(['materialCertificate', 'inventory.item.unit', 'inventory.warehouse'])
            ->orderBy('expiry_date')->orderBy('i_inventory_batches.id')->limit(30)->get()
            ->filter(fn (InventoryBatch $lot): bool => ! ReagentRegister::unavailable($lot))
            ->map(fn (InventoryBatch $lot): array => $this->choice($lot, $lot->materialCertificate))->values();
    }

    /** @return array<string,mixed> */
    private function choice(InventoryBatch $lot, ReferenceMaterialCertificate $document, ?ReagentConsumption $use = null): array
    {
        $position = $lot->inventory;

        return [
            'id' => $use?->id ?? $lot->id, 'batch_id' => $lot->id, 'lot' => $lot->batch_number,
            'name' => $use?->reagent_name ?? $position?->item?->name, 'unit' => $position?->item?->unit?->code,
            'warehouse' => $position?->warehouse?->name, 'quantity' => $use?->quantity_used ?? $lot->qty_remaining,
            'date' => $use?->date->toDateString(), 'project' => $use?->project,
            'expiry' => $use ? $use->expiry_at_use : InventoryAvailability::expiry($position->item, $lot),
            'certificate' => $document->identity($lot->id), 'properties' => $document->properties, 'matrix' => $document->matrix,
        ];
    }

    /** @param array<string,mixed> $values */
    public function record(MethodValidation $method, MethodValidationStudy $study, User $actor, User $performer, array $values): void
    {
        $lab = $method->lab_id;
        $reference = $study->characteristic === 'trueness';
        $study->reference_value = $reference ? ($values['reference_value'] ?? null) : null;
        $study->reference_uncertainty = $reference ? ($values['reference_uncertainty'] ?? null) : null;
        if ($study->material_use_id || isset($values['batch_id']) || isset($values['material_use_id'])) {
            abort_unless(ReagentRegister::readable($actor), 403);
        }
        if (! isset($values['batch_id']) && ! isset($values['material_use_id'])) {
            $study->material_evidence = null;
            $study->material_use_id = null;

            return;
        }

        $documentId = (int) $values['material_certificate_id'];
        if (isset($values['batch_id'])) {
            abort_unless($actor->can('add_reagent_consumption'), 403);
            $lot = $this->lots($lab, $actor)->whereKey($values['batch_id'])->where('material_certificate_id', $documentId)
                ->with('inventory.item')->first();
            if (! $lot?->inventory?->item) {
                throw ValidationException::withMessages(['batch_id' => 'O lote ou a versão do certificado mudou. Volte a escolher um material libertado.']);
            }
            $use = $this->consume->execute($lab, $actor, $lot->inventory->item, [
                'batch_id' => $lot->id, 'warehouse_id' => $lot->inventory->warehouse_id, 'material_certificate_id' => $documentId,
                'quantity_used' => $values['quantity_used'], 'used_by' => $performer->name, 'date' => $values['performed_at'],
                'usage_type' => 'experiment', 'project' => $method->reference().' · '.$study->label(),
                'remarks' => $method->title.' · Característica #'.$study->id,
            ])['consumption'];
        } else {
            $use = $this->catalogue->consumptions($lab, $actor)->whereKey($values['material_use_id'])
                ->where('material_certificate_id', $documentId)->whereNull('sample_entry_id')->whereNull('preparation_batch_id')
                ->unreversed()->lockForUpdate()->first();
        }
        if (! $use || $use->date->toDateString() !== $values['performed_at']) {
            throw ValidationException::withMessages(['material_use_id' => 'Escolha o consumo activo desse dia e confira a versão do certificado.']);
        }
        $use->refresh()->load(['materialCertificate', 'batch.inventory.item.unit', 'batch.inventory.warehouse', 'reversal']);
        if ($this->unavailable($use)) {
            throw ValidationException::withMessages(['material_use_id' => 'O consumo ou a rastreabilidade do material requer revisão.']);
        }
        $document = $use->materialCertificate;
        $property = $document->properties[$values['property_index'] ?? -1] ?? null;
        $factor = null;
        if ($reference) {
            if (! $property || ! MethodValidationEvidence::sameUnit($method->unit, $property['unit'])) {
                throw ValidationException::withMessages(['property_index' => 'Escolha a propriedade do certificado na unidade do método.']);
            }
            $study->reference_value = $this->figure((float) $property['value']);
            if (filled($property['uncertainty'] ?? null)) {
                $factor = (float) ($values['reference_factor'] ?? 0);
                if ($factor < 1 || (preg_match('/^\s*k\s*=\s*(\d+(?:[.,]\d+)?)\s*$/iu', $property['coverage'] ?? '', $match)
                    && (float) str_replace(',', '.', $match[1]) !== $factor)) {
                    throw ValidationException::withMessages(['reference_factor' => 'Confirme o factor de cobertura declarado para obter a incerteza-padrão.']);
                }
                $study->reference_uncertainty = $this->figure((float) $property['uncertainty'] / $factor);
            }
        }
        $study->material_use_id = $use->id;
        $study->material_evidence = [
            ...Arr::except($this->choice($use->batch, $document, $use), ['properties', 'project']),
            'certificate' => $document->identity(), 'property' => $reference ? $property : null,
            'property_index' => $reference ? (int) $values['property_index'] : null, 'factor' => $factor,
            'signature' => $this->signature($use),
        ];
    }

    private function figure(float $number): float
    {
        if (! is_finite($number) || abs($number) > 100000000000 || round($number, 12) == 0.0) {
            throw ValidationException::withMessages(['property_index' => 'O valor ou a incerteza não é representável nesta escala. Confira a propriedade e a unidade.']);
        }

        return round($number, 12);
    }

    private function signature(ReagentConsumption $use): string
    {
        $events = collect($use->batch->quality_log)->whereIn('action', ['report', 'reopened', 'impact', 'hold', 'release', 'material_withdrawn']);

        return MethodValidationEvidence::signature([$use->getRawOriginal(), $use->materialCertificate->getRawOriginal(), $events->values()->all()]);
    }

    private function unavailable(ReagentConsumption $use): bool
    {
        $lot = $use->batch;
        $document = $use->materialCertificate;
        if (! $lot || ! $document || $use->reversal || ! $lot->is_reference_material || $use->lab_id !== $lot->lab_id
            || $document->lab_id !== $lot->lab_id || $lot->material_certificate_id !== $document->id || $document->batch_id !== $lot->originId()
            || $lot->release_state !== 'released' || $document->decision !== 'approved'
            || $use->date->gt($document->expires_on) || ! $use->expiry_at_use || $use->date->toDateString() > $use->expiry_at_use
            || ! $lot->expiry_date || $use->date->gt($lot->expiry_date)) {
            return true;
        }

        $root = $document->batch;
        if (! $root || $root->material_certificate_id !== $document->id || $root->lab_id !== $lot->lab_id) {
            return true;
        }
        $root->setRelation('materialCertificate', $document);

        return ReferenceMaterialRegister::traceBlock($root) !== null || DB::table('i_inventory_batches as b')
            ->where('b.lab_id', $lot->lab_id)->where('b.id', $lot->id)
            ->whereExists(ReagentTraceability::pendingOrigins(true))->exists();
    }

    public function changed(MethodValidationStudy $study): bool
    {
        if (! $study->material_use_id) {
            return false;
        }
        $use = $study->materialUse;

        return ! $use || $use->lab_id !== $study->lab_id || $this->unavailable($use)
            || ! hash_equals($study->material_evidence['signature'] ?? '', $this->signature($use));
    }

    /** @return array<string,mixed>|null */
    public function card(MethodValidationStudy $study, User $actor): ?array
    {
        if (! $study->material_use_id || ! ReagentRegister::readable($actor)) {
            return null;
        }
        $saved = $study->material_evidence;

        return [
            ...Arr::except($saved, 'signature'),
            'url' => ReferenceMaterialCertificate::versionUrl($saved['batch_id'], $saved['certificate']['version']),
            'usage_url' => route('vap-inventory.reagents.consumption.show', $study->material_use_id),
        ];
    }
}
