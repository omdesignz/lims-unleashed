<?php

namespace App\Services;

use App\Actions\PrepareSampleEntryPayload;
use App\Models\CustomerRequest;
use App\Models\PackagingCategory;
use App\Models\User;
use App\Models\VAPSampleEntry;
use App\Support\PersonnelQualificationGate;
use App\Support\SampleEntryValidation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PortalSampleIntake
{
    public function __construct(
        private readonly AnalysisCatalogue $catalogue,
        private readonly PortalSampleLabels $labels,
        private readonly PersonnelQualificationGate $qualifications,
        private readonly SampleEntryValidation $validation,
        private readonly PrepareSampleEntryPayload $preparation,
    ) {}

    public function find(int $labId, int $id, bool $lock = false): CustomerRequest
    {
        $query = CustomerRequest::query()->forLaboratory($labId)->contactable()
            ->where('request_type', 'analysis_request');

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    /** @return array{scope:array<string,mixed>,revision:string,approved:bool,changed:bool,configuration_changed:bool} */
    public function review(CustomerRequest $ticket, ?int $productId): array
    {
        return Arr::except($this->inspect($ticket, $productId), ['snapshot', 'configuration_revision']);
    }

    /** @return array<string, mixed> */
    private function inspect(CustomerRequest $ticket, ?int $productId): array
    {
        $details = collect($ticket->extra_data)->all();
        $approval = $details['intake_approval'] ?? [];
        $scope = $this->catalogue->resolve($details, $productId ?? data_get($approval, 'scope.product_id'));
        if (! $scope['product_id'] || ($productId && $productId !== $scope['product_id'])) {
            throw ValidationException::withMessages(['product_id' => 'Confirme o produto do pedido no catálogo.']);
        }

        $rows = collect($ticket->intakeRows());
        if ($rows->contains(fn (array $row): bool => (isset($row['product_id']) && (int) $row['product_id'] !== $scope['product_id'])
            || (isset($row['matrix_id']) && (int) $row['matrix_id'] !== $scope['matrix_id']))) {
            throw ValidationException::withMessages(['rows' => 'As amostras têm produtos ou matrizes diferentes. Verifique cada linha com o cliente.']);
        }

        $packages = $rows->where('received', false)->pluck('packaging_id')->filter()->unique();
        if (PackagingCategory::query()->whereIn('id', $packages)->count() !== $packages->count()) {
            throw ValidationException::withMessages(['rows' => 'Uma embalagem está arquivada. Confirme a embalagem com o cliente.']);
        }

        $profileIds = array_column($scope['profiles'], 'id');
        $snapshot = $this->preparation->analyticalScopeSnapshot($scope['product_id'], $profileIds, $scope['department_id']);
        if (($snapshot['resolved_profile_ids'] ?? []) !== $profileIds || ($snapshot['matrix_id'] ?? null) !== $scope['matrix_id']
            || empty($snapshot['required_parameters'])) {
            throw ValidationException::withMessages(['revision' => 'A configuração das análises mudou. Actualize o pedido e verifique os perfis.']);
        }

        $configuration = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $revision = hash('sha256', json_encode([$ticket->analysisRevision(), $scope, $configuration], JSON_THROW_ON_ERROR));
        $previousScope = $approval['scope'] ?? $details['submitted_scope'] ?? null;

        return [
            'scope' => $scope,
            'snapshot' => $snapshot,
            'configuration_revision' => $configuration,
            'configuration_changed' => isset($approval['configuration_revision']) && $approval['configuration_revision'] !== $configuration,
            'revision' => $revision,
            'approved' => ($approval['revision'] ?? null) === $revision,
            'changed' => $previousScope !== null ? $previousScope != $scope : empty($details['product_id']),
        ];
    }

    /** @return array{scope:array<string,mixed>,revision:string,approved:bool,changed:bool,configuration_changed:bool} */
    public function approvedForDelivery(CustomerRequest $ticket): array
    {
        if (! in_array($ticket->portal_status, ['pending', 'in_progress'], true)) {
            throw ValidationException::withMessages(['code' => 'Este pedido está encerrado.']);
        }
        if (! isset($ticket->extra_data['intake_approval']['revision'])) {
            throw ValidationException::withMessages(['code' => 'O laboratório ainda não aprovou o pedido.']);
        }
        try {
            $review = $this->review($ticket, null);
        } catch (ValidationException) {
            $review = null;
        }
        if (! ($review['approved'] ?? false)) {
            throw ValidationException::withMessages(['code' => 'O pedido mudou. O laboratório tem de confirmar a aprovação antes de utilizar as etiquetas.']);
        }

        return $review;
    }

    /** @return array<string, mixed> */
    public function scan(int $labId, User $operator, string $code): array
    {
        ['ticket' => $id, 'index' => $index] = $this->labels->identify($code);
        $ticket = $this->find($labId, $id);
        $this->labels->verify($ticket, $index, $code);
        $review = $this->approvedForDelivery($ticket);
        $this->qualifications->ensure($operator, 'sample_intake_validation', $review['scope']['department_id'], $labId);
        $rows = $ticket->intakeRows();
        if (! isset($rows[$index])) {
            throw ValidationException::withMessages(['code' => 'A etiqueta não corresponde a uma amostra deste pedido.']);
        }

        $row = $rows[$index];
        if ($row['received']) {
            $number = VAPSampleEntry::query()->forCustomerRequest($ticket)
                ->whereNotNull('received_at')->where('client_submitted_info->batch_sample_index', $row['batch_index'])->value('code');
            throw ValidationException::withMessages([
                'code' => 'Esta amostra já foi recebida. '.($number ? 'Registo '.$number.'.' : 'Não será registada novamente.'),
            ]);
        }

        return [
            'ticket' => [
                'id' => $ticket->id, 'reference' => $ticket->reference,
                'customer' => $ticket->customer->name, 'site' => $ticket->warehouse->name ?: $ticket->warehouse->address,
                'revision' => $review['revision'], 'product' => $review['scope']['product_name'],
                'notes' => $ticket->extra_data['notes'] ?? null,
                'collection_type' => ($ticket->extra_data['collection_required'] ?? false) ? 'programmed' : 'direct',
                'total' => count($rows), 'received_indexes' => collect($rows)->where('received', true)->keys()->all(),
            ],
            'sample' => [
                'code' => $code, 'index' => $index, 'name' => filled($row['sample_name'] ?? null) ? $row['sample_name'] : $review['scope']['product_name'],
                ...Arr::only($row, ['lot', 'quantity', 'packaging', 'notes']),
            ],
        ];
    }

    /** @param array<string, mixed> $data */
    public function approve(CustomerRequest $ticket, User $operator, array $data): void
    {
        if (! collect($ticket->intakeRows())->contains('received', false)) {
            throw ValidationException::withMessages(['rows' => 'Este pedido já não tem amostras por receber.']);
        }

        $review = $this->verifiedReview($ticket, $operator, $data);
        if ($review['approved']) {
            throw ValidationException::withMessages(['revision' => 'Este pedido já foi aprovado. Actualize a página.']);
        }
        $pending = $ticket->pendingCorrection();
        if (($review['changed'] || $pending) && empty($data['confirm_changes'])) {
            throw ValidationException::withMessages(['confirm_changes' => 'Confirme com o cliente as alterações ao pedido.']);
        }
        $details = collect($ticket->extra_data)->all();
        if (isset($details['intake_approval'])) {
            $details['approval_history'][] = $details['intake_approval'];
        }
        $details['intake_approval'] = [
            'approved_by_id' => $operator->id, 'approved_at' => now()->toIso8601String(),
            'configuration_revision' => $review['configuration_revision'],
            'revision' => $review['revision'], 'scope' => $review['scope'], 'changes_confirmed' => $review['changed'] || $pending !== null,
        ];
        abort_unless($ticket->update(['status' => 'in_progress', 'answered' => false, 'extra_data' => $details]), 409);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{payloads:Collection<int, array<string, mixed>>, snapshot:array<string,mixed>}
     */
    public function receipt(CustomerRequest $ticket, User $operator, array $data): array
    {
        $review = $this->verifiedReview($ticket, $operator, $data);
        if (! $review['approved']) {
            throw ValidationException::withMessages(['revision' => 'É necessária a aprovação do pedido actualizado antes da recepção.']);
        }

        $scope = $review['scope'];
        $rows = $ticket->intakeRows();
        $selected = collect($data['rows'])->map(fn (mixed $index): int => (int) $index);
        if ($selected->duplicates()->isNotEmpty() || $selected->contains(fn (int $index): bool => ! isset($rows[$index]))) {
            throw ValidationException::withMessages(['rows' => 'A selecção contém uma amostra repetida ou inexistente. Verifique o pedido.']);
        }

        $unavailable = $selected->filter(fn (int $index): bool => $rows[$index]['received']);
        if ($unavailable->isNotEmpty()) {
            $positions = $unavailable->map(fn (int $index): int => $index + 1)->join(', ', ' e ');
            $message = $unavailable->count() === 1
                ? 'A amostra '.$positions.' já foi recebida.'
                : 'As amostras '.$positions.' já foram recebidas.';
            $errors = ['rows' => $message.' Retire da lista o que já foi registado.'];
            foreach ($unavailable as $index) {
                $errors['received.'.$index] = 'Já recebida';
            }

            throw ValidationException::withMessages($errors);
        }

        if (isset($data['codes'])) {
            $this->labels->verifyDelivery($ticket, $selected->all(), $data['codes']);
        }

        $receivedAt = now()->toDateTimeString();

        $payloads = $selected->map(function (int $index) use ($ticket, $data, $scope, $rows, $receivedAt): array {
            $row = $rows[$index];

            return $this->validation->validate([
                'portal_request_id' => $ticket->id,
                'lab_id' => $ticket->lab_id, 'customer_id' => $ticket->customer_id, 'warehouse_id' => $ticket->warehouse_id,
                'department_id' => $scope['department_id'], 'sample_type' => $data['sample_type'],
                'name' => filled($row['sample_name'] ?? null) ? $row['sample_name'] : $scope['product_name'],
                'packaging_id' => $row['packaging_id'] ?? null,
                'received_at' => $receivedAt, 'status' => 'POR_INICIAR',
                'requested_services' => array_column($scope['profiles'], 'id'),
                'obs' => $row['notes'] ?? null,
                'client_submitted_info' => [
                    ...Arr::only($data, ['collection_type', 'conditioning_status', 'integrity_observations', 'chain_of_custody_notes']),
                    ...Arr::only($scope, ['product_id', 'product_name', 'matrix_id', 'matrix']),
                    'request_origin' => 'client',
                    'requested_profile_ids' => array_column($scope['profiles'], 'id'),
                    'batch_sample_index' => $row['batch_index'],
                ],
            ], $ticket->lab_id);
        });

        return [
            'payloads' => $payloads,
            'snapshot' => [...$review['snapshot'], 'intake_method' => isset($data['codes']) ? 'portal_qr' : 'portal_manual'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function verifiedReview(CustomerRequest $ticket, User $operator, array $data): array
    {
        if (! in_array($ticket->portal_status, ['pending', 'in_progress'], true)) {
            throw ValidationException::withMessages(['rows' => 'Este pedido está encerrado.']);
        }
        $review = $this->inspect($ticket, isset($data['product_id']) ? (int) $data['product_id'] : null);
        $this->qualifications->ensure($operator, 'sample_intake_validation', $review['scope']['department_id'], $ticket->lab_id);
        if ($review['revision'] !== $data['revision']) {
            throw ValidationException::withMessages(['revision' => 'O pedido ou o catálogo mudou. Actualize a página para confirmar os dados actuais.']);
        }

        return $review;
    }
}
