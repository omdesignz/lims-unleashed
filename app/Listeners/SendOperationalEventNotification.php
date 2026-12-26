<?php

namespace App\Listeners;

use App\Enums\Orders\InventoryOrderTrackingStatus;
use App\Events\AnalysisResultsApproved;
use App\Events\AnalysisResultsInserted;
use App\Events\AnalysisResultsValidated;
use App\Events\AnalysisResultsVerified;
use App\Events\CollectionProcessed;
use App\Events\CounterAnalysisResultsApproved;
use App\Events\CounterAnalysisResultsInserted;
use App\Events\CounterAnalysisResultsVerified;
use App\Events\InventoryOrderUpdatedEvent;
use App\Events\OrderDeliveredEvent;
use App\Events\ReagentConsumed;
use App\Events\StockUpdated;
use App\Models\InventoryOrder;
use App\Services\LaboratoryApprovalChain;
use App\Support\NotificationTemplateService;

class SendOperationalEventNotification
{
    public function __construct(private readonly NotificationTemplateService $templates) {}

    public function handle(object $event): void
    {
        [$key, $context, $actorId] = match ($event::class) {
            CollectionProcessed::class => ['lab.collection.processed', $this->laboratoryContext($event), $event->user->id],
            AnalysisResultsInserted::class => [$this->insertedKey('lab.results.inserted', $event), $this->laboratoryContext($event), $event->user->id],
            AnalysisResultsVerified::class => ['lab.results.verified', $this->laboratoryContext($event), $event->user->id],
            AnalysisResultsApproved::class => ['lab.results.approved', $this->laboratoryContext($event), $event->user->id],
            CounterAnalysisResultsInserted::class => [$this->insertedKey('lab.counter_results.inserted', $event), $this->laboratoryContext($event), $event->user->id],
            CounterAnalysisResultsVerified::class => ['lab.counter_results.verified', $this->laboratoryContext($event), $event->user->id],
            CounterAnalysisResultsApproved::class => ['lab.counter_results.approved', $this->laboratoryContext($event), $event->user->id],
            AnalysisResultsValidated::class => ['lab.results.validated', $this->validationContext($event), $event->user_id],
            InventoryOrderUpdatedEvent::class => ['inventory.order.updated', $this->orderContext($event->order), auth()->id()],
            OrderDeliveredEvent::class => ['inventory.order.delivered', $this->orderContext($event->order), $event->user->id],
            StockUpdated::class => ['inventory.stock.updated', $this->stockContext($event), $event->transaction->user_id],
            ReagentConsumed::class => ['inventory.reagent.consumed', $this->consumptionContext($event), $event->consumption->user_id],
            default => [null, [], null],
        };

        if ($key) {
            $this->templates->notifyPermission($key, $context, $actorId);
        }
    }

    /**
     * Entered results go to the next people in the laboratory's approval chain:
     * verifiers, or approvers where the laboratory works with two approvals.
     */
    private function insertedKey(string $key, object $event): string
    {
        $labId = $event->code?->collection?->sampleEntry?->lab_id;

        return app(LaboratoryApprovalChain::class)->forLab($labId === null ? null : (int) $labId)->requiresVerification()
            ? $key
            : $key.'_for_approval';
    }

    /** @return array<string, scalar|null> */
    private function laboratoryContext(object $event): array
    {
        $code = $event->code ?? null;

        return [
            'lab_code_id' => $code?->id,
            'collection_product_id' => $event->collectionProductId ?? null,
            'sample_code' => $code?->sampleReference() ?? $event->customer?->code ?? $event->customer?->name ?? 'Amostra',
            'sample_url' => url('/analysis'),
            'results_url' => url('/analysis'),
            'actor_name' => $event->user?->name,
        ];
    }

    /** @return array<string, scalar|null> */
    private function validationContext(AnalysisResultsValidated $event): array
    {
        return [
            'result_id' => $event->result->id,
            'document_number' => $event->result->code_label ?: ('Resultado #'.$event->result->id),
            'document_url' => url('/analysis'),
        ];
    }

    /** @return array<string, scalar|null> */
    private function orderContext(InventoryOrder $order): array
    {
        return [
            'lab_id' => $order->lab_id,
            'order_number' => $order->reference ?: ('#'.$order->id),
            'status' => match ($order->status) {
                InventoryOrderTrackingStatus::PARTIALLY_RECEIVED => 'recebido parcialmente',
                InventoryOrderTrackingStatus::RECEIVED => 'recebido',
                InventoryOrderTrackingStatus::ORDERED => 'encomendado',
                InventoryOrderTrackingStatus::PENDING => 'pendente',
                InventoryOrderTrackingStatus::CANCELLED => 'cancelado',
                InventoryOrderTrackingStatus::APPROVED => 'aprovado',
                InventoryOrderTrackingStatus::REJECTED => 'rejeitado',
                default => $order->status?->value,
            },
            'order_url' => route('vap-inventory.orders.show', $order),
        ];
    }

    /** @return array<string, scalar|null> */
    private function stockContext(StockUpdated $event): array
    {
        return [
            'lab_id' => $event->transaction->lab_id,
            'item_name' => $event->transaction->item?->name ?? 'Item',
            'quantity' => $event->transaction->qty,
            'unit' => $event->transaction->item?->unit?->code ?? '',
            'inventory_url' => $event->transaction->batch_id
                ? route('vap-inventory.lots.show', $event->transaction->batch_id) : route('inventory.index'),
        ];
    }

    /** @return array<string, scalar|null> */
    private function consumptionContext(ReagentConsumed $event): array
    {
        return [
            'lab_id' => $event->consumption->lab_id,
            'item_name' => $event->consumption->reagent_name ?: 'Reagente',
            'quantity' => $event->consumption->quantity_used,
            'inventory_url' => route('vap-inventory.reagents.consumption.show', $event->consumption),
        ];
    }
}
