<?php

namespace App\Actions;

use App\Models\Department;
use App\Models\InventoryBatch;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Services\InventoryAvailability;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\RawMaterialControl;
use App\Support\InventoryQuantity;
use App\Support\LaboratoryWorkflowNotifier;
use App\Support\PersonnelQualificationGate;
use App\Support\SampleEntryValidation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RegisterRawMaterialSamples
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly PersonnelQualificationGate $qualifications,
        private readonly SampleEntryValidation $validation,
        private readonly CreateSampleEntry $createSample,
        private readonly LaboratoryWorkflowNotifier $notifier,
    ) {}

    /**
     * Register one internal sample per department of the material's plan, for the departments that still have none.
     *
     * @return Collection<int, VAPSampleEntry>
     */
    public function execute(int $lab, int $user, int $batch): Collection
    {
        abort_if(request()->hasSession() && request()->session()->has('impersonate'), 403);

        return DB::transaction(function () use ($lab, $user, $batch): Collection {
            $operator = $this->access->operator($user, $lab, 'add_samples');
            $root = InventoryBatch::where('lab_id', $lab)->whereNull('root_batch_id')->where('control_required', true)
                ->with('inventory.item.unit')->lockForUpdate()->findOrFail($batch);
            $plan = RawMaterialControl::plan($root);
            if (! $plan || ! RawMaterialControl::scope($plan)['complete']) {
                throw ValidationException::withMessages(['lot' => 'O plano de controlo deste material está incompleto. Reveja o produto, os perfis e o local na ficha do item.']);
            }
            $missing = RawMaterialControl::missing($plan, RawMaterialControl::samples($root));
            if (! $missing) {
                throw ValidationException::withMessages(['lot' => 'As amostras de controlo deste lote já estão registadas.']);
            }
            if ($root->release_state !== 'held' || InventoryQuantity::compare($root->qty_remaining, 0) <= 0) {
                throw ValidationException::withMessages(['lot' => 'Só é possível colher amostras de um lote em quarentena com saldo.']);
            }

            $departments = Department::whereKey(array_keys($missing))->get()->keyBy('id');
            $item = $root->inventory->item;
            $samples = collect($missing)->map(function (array $profiles, int $department) use ($root, $plan, $item, $operator, $lab, $departments): VAPSampleEntry {
                $this->qualifications->ensure($operator, 'sample_intake_validation', $department, $lab);
                $payload = $this->validation->validate([
                    'name' => $item->name,
                    'sample_type' => 'MATERIA_PRIMA',
                    'customer_id' => $plan->customer_id,
                    'warehouse_id' => $plan->warehouse_id,
                    'lab_id' => $lab,
                    'department_id' => $department,
                    'received_at' => now()->toDateTimeString(),
                    'status' => 'POR_INICIAR',
                    'requested_services' => in_array($plan->material_category, ['culture_medium', 'reagent'], true)
                        ? 'Ensaio de aceitação do lote' : 'Controlo interno de matéria-prima',
                    'obs' => $plan->sampling_notes,
                    'client_submitted_info' => [
                        'request_origin' => 'internal',
                        'product_id' => $plan->product_id,
                        'product_name' => $plan->product->name,
                        'matrix_id' => $plan->product->matrix_id,
                        'requested_profile_ids' => $profiles,
                        'quality_control_purpose' => 'raw_material_release',
                        'analysis_discipline' => self::discipline($departments->get($department)),
                        'material_category' => $plan->material_category,
                        'qc_decision' => 'hold_until_release',
                        'lot' => $root->batch_number,
                        'supplier_name' => RawMaterialControl::order($root)?->supplier?->name ?? ($root->preparation ? 'Preparação interna' : null),
                        'quantity' => trim($root->qty_received.' '.$item->unit?->code),
                        'expiry_date' => InventoryAvailability::expiry($item, $root),
                    ],
                ], $lab);

                return $this->createSample->execute($operator, $payload, stockLot: $root->id)
                    ->fresh(['collectionProduct.code', 'warehouse', 'receivedBy']);
            })->values();
            $samples->each(fn (VAPSampleEntry $sample) => $this->notifier->notifySampleCollectionLinked($sample, $operator));
            $root->recordDecision($operator, 'control', 'Amostras de controlo registadas · '.$samples->pluck('code')->join(', ').'.', [
                'by_control' => (bool) data_get(last($root->quality_log ?? []), 'by_control'),
            ]);
            abort_unless($root->save(), 409);

            return $samples;
        }, 3);
    }

    /**
     * After a receipt: the lot is already safe in quarantine, so an operator who cannot
     * register samples leaves them for the laboratory instead of losing the receipt.
     *
     * @param  iterable<InventoryBatch>  $lots
     * @return list<string>
     */
    public function afterReceipt(User $operator, iterable $lots): array
    {
        $codes = [];
        foreach ($lots as $lot) {
            if (! $lot->control_required) {
                continue;
            }
            try {
                array_push($codes, ...$this->execute($lot->lab_id, $operator->id, $lot->id)->pluck('code'));
            } catch (AuthorizationException|ValidationException|HttpExceptionInterface) {
                continue;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $codes;
    }

    private static function discipline(?Department $department): string
    {
        return Str::contains(Str::lower(Str::ascii($department?->name.' '.$department?->code)), 'micro') ? 'microbiology' : 'chemistry';
    }
}
