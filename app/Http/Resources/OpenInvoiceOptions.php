<?php

namespace App\Http\Resources;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OpenInvoiceOptions
{
    public static function forSite(Request $request): JsonResponse
    {
        $labId = (int) $request->attributes->get('proposal_laboratory_id');
        $filter = $request->validate([
            'customer_id' => ['required', 'integer', 'min:1'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(Invoice::query()
            ->where('lab_id', $labId)->paymentStatus('unpaid')
            ->where('customer_id', $filter['customer_id'])->where('warehouse_id', $filter['warehouse_id'])
            ->whereHas('warehouse', fn (Builder $site) => $site->whereNull('deleted_at')->where('customer_id', $filter['customer_id'])->whereHas('customer'))
            ->whereLike('inv_no', '%'.($filter['q'] ?? '').'%')
            ->oldest('date')->orderBy('id')->limit(50)->get(['id', 'inv_no', 'amount_due', 'date']));
    }
}
