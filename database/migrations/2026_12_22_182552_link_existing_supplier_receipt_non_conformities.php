<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('v_non_conformities')->where('occurrence_area', 'procurement_receipt')
            ->whereNull('qualification_supplier_id')->whereNotNull('evidence')
            ->select(['id', 'lab_id', 'evidence'])->chunkById(250, function (Collection $cases): void {
                $evidence = $cases->mapWithKeys(fn (object $case): array => [$case->id => json_decode($case->evidence, true)]);
                $ids = $evidence->pluck('order_id')->filter(fn (mixed $id): bool => is_int($id) && $id > 0);
                $orders = DB::table('i_orders')->whereIn('id', $ids)->get(['id', 'lab_id', 'supplier_id'])->keyBy('id');
                foreach ($cases as $case) {
                    $data = $evidence->get($case->id);
                    $id = $data['order_id'] ?? null;
                    $order = is_int($id) ? $orders->get($id) : null;
                    if ($order && $order->lab_id === $case->lab_id && $order->supplier_id && $order->supplier_id === ($data['supplier_id'] ?? null)) {
                        DB::table('v_non_conformities')->where('id', $case->id)->whereNull('qualification_supplier_id')->update([
                            'qualification_supplier_id' => $order->supplier_id, 'supplier_order_id' => $order->id,
                            'supplier_link' => json_encode(['kind' => 'historical_receipt'], JSON_THROW_ON_ERROR),
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        DB::table('v_non_conformities')->where('supplier_link->kind', 'historical_receipt')
            ->update(['qualification_supplier_id' => null, 'supplier_order_id' => null, 'supplier_link' => null]);
    }
};
