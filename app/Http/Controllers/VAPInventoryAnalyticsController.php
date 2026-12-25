<?php

namespace App\Http\Controllers;

use App\Actions\CreateRestockOrders;
use App\Exports\InventoryReportExport;
use App\Models\Inventory;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrderDetail;
use App\Models\ItemCategory;
use App\Models\ReagentConsumption;
use App\Models\VAPLab;
use App\Services\InventoryAnalyticsReport;
use App\Services\InventoryAvailability;
use App\Services\InventoryCatalogueRead;
use App\Services\InventoryLotRegister;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class VAPInventoryAnalyticsController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $laboratoryAccess,
        private readonly InventoryCatalogueRead $catalogue,
        private readonly InventoryLotRegister $lots,
    ) {}

    public function index(Request $request)
    {
        $categories = ItemCategory::active()->whereIn('inventory_type', $this->catalogue->allowedTypes($request->user()))->get();
        $warehouses = InventoryItemWarehouse::with('location')
            ->where('lab_id', $this->laboratoryAccess->activeLabId())->active()->get();

        // Call the internal logic method instead of the Request-bound one
        $initialData = $this->fetchAnalyticsData([
            'dateRange' => '30d',
            'categoryId' => $request->category_id,
            'warehouseId' => $request->warehouse_id,
        ]);

        return inertia('VAPInventory/Analytics/Index', [
            'categories' => $categories,
            'warehouses' => $warehouses,
            'initialData' => $initialData,
        ]);
    }

    /**
     * Public API endpoint for AJAX/Inertia refreshes
     */
    public function getAnalyticsData(Request $request)
    {
        // Pass the request input as an array to the logic method
        $data = $this->fetchAnalyticsData($request->all());

        return response()->json($data);
    }

    public function getRealtimeData(Request $request): JsonResponse
    {
        $data = $this->fetchAnalyticsData([
            'dateRange' => $request->input('dateRange', '30d'),
            'startDate' => $request->input('startDate'),
            'endDate' => $request->input('endDate'),
            'categoryId' => $request->input('categoryId', $request->input('category_id')),
            'warehouseId' => $request->input('warehouseId', $request->input('warehouse_id')),
        ]);

        return response()->json([
            ...$data,
            'refreshedAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * Internal logic method that handles the actual data processing
     */
    private function fetchAnalyticsData(array $filters)
    {
        // Wrap filters in a collection or object for easier access if preferred,
        // or just access the array keys.
        $dateRange = $this->getDateRange(
            $filters['dateRange'] ?? '30d',
            $filters['startDate'] ?? null,
            $filters['endDate'] ?? null
        );

        $catId = (int) ($filters['categoryId'] ?? 0) ?: null;
        $whId = (int) ($filters['warehouseId'] ?? 0) ?: null;

        return [
            'scope' => ['categoryId' => $catId, 'warehouseId' => $whId],
            'consumptionTrend' => $this->getConsumptionTrendData($dateRange, $catId, $whId),
            'stockDistribution' => $this->getStockDistributionData($catId, $whId),
            'monthlyComparison' => $this->getMonthlyComparisonData($dateRange, $catId, $whId),
            'topReagents' => $this->getTopReagentsData($dateRange, $whId, $catId),
            'consumptionHistory' => $this->getConsumptionHistory($dateRange, $catId, $whId),
            'metrics' => $this->getMetrics($dateRange, $catId, $whId),
        ];
    }

    private function getDateRange($range, $startDate = null, $endDate = null)
    {
        $end = $endDate ? Carbon::parse($endDate)->startOfDay() : Carbon::today();
        $start = $startDate ? Carbon::parse($startDate)->startOfDay() : match ($range) {
            '7d' => $end->copy()->subDays(6),
            '30d' => $end->copy()->subDays(29),
            '90d' => $end->copy()->subDays(89),
            '1y' => $end->copy()->subYear()->addDay(),
            default => $end->copy()->subDays(29),
        };

        return [
            'start' => $start,
            'end' => $end,
        ];
    }

    private function getConsumptionTrendData($dateRange, $categoryId = null, $warehouseId = null)
    {
        $query = $this->consumption($categoryId, $warehouseId)->whereBetween('date', [$dateRange['start'], $dateRange['end']]);

        // Group by day
        // Reagents have their own units: `records` compares days across reagents.
        return $query->select(
            DB::raw('DATE(date) as date'),
            DB::raw('SUM(quantity_used) as quantity'),
            DB::raw('COUNT(*) as records')
        )
            ->groupBy(DB::raw('DATE(date)'))
            ->orderBy('date')
            ->get()
            ->map(function ($item) {
                return [
                    'date' => $item->date,
                    'quantity' => (float) $item->quantity,
                    'records' => (int) $item->records,
                ];
            });
    }

    private function getStockDistributionData($categoryId = null, $warehouseId = null)
    {
        return $this->positions($categoryId, $warehouseId)
            ->leftJoin('i_items', 'inventory.item_id', '=', 'i_items.id')
            ->leftJoin('item_categories', 'i_items.category_id', '=', 'item_categories.id')
            // Select only what the chart needs
            ->select(
                'item_categories.name as category_name',
                DB::raw('SUM(inventory.qty_available) as total_quantity'),
                DB::raw('COUNT(CASE WHEN '.InventoryAvailability::usableSql().' > 0 THEN 1 END) as stocked_positions')
            )

            // Group by name and ID (ID ensures uniqueness, name is for the label)
            ->groupBy('item_categories.name', 'item_categories.id')
            ->orderByDesc('total_quantity')
            ->get()
            ->map(function ($row) {
                return [
                    'category' => $row->category_name ?? 'Sem categoria',
                    'quantity' => (float) $row->total_quantity,
                    'positions' => (int) $row->stocked_positions,
                ];
            });
    }

    private function getMonthlyComparisonData($dateRange, $categoryId = null, $warehouseId = null)
    {
        $currentYear = $dateRange['end']->year;
        $previousYear = $currentYear - 1;

        $query = $this->consumption($categoryId, $warehouseId);

        // Current year data
        $currentYearData = $query->clone()
            ->whereYear('date', $currentYear)
            ->select(
                DB::raw('EXTRACT(MONTH FROM date) as month'),
                DB::raw('SUM(quantity_used) as total'),
                DB::raw('COUNT(*) as records')
            )
            ->groupBy(DB::raw('EXTRACT(MONTH FROM date)'))
            ->orderBy('month')
            ->get()
            ->keyBy('month');

        // Previous year data
        $previousYearData = $query->clone()
            ->whereYear('date', $previousYear)
            ->select(
                DB::raw('EXTRACT(MONTH FROM date) as month'),
                DB::raw('SUM(quantity_used) as total'),
                DB::raw('COUNT(*) as records')
            )
            ->groupBy(DB::raw('EXTRACT(MONTH FROM date)'))
            ->orderBy('month')
            ->get()
            ->keyBy('month');

        $months = [];
        for ($i = 1; $i <= 12; $i++) {
            $monthName = Carbon::create()->month($i)->format('M');
            $current = $currentYearData->get($i)->total ?? 0;
            $previous = $previousYearData->get($i)->total ?? 0;

            $months[] = [
                'month' => $monthName,
                'current' => (float) $current,
                'previous' => (float) $previous,
                'current_records' => (int) ($currentYearData->get($i)->records ?? 0),
                'previous_records' => (int) ($previousYearData->get($i)->records ?? 0),
            ];
        }

        return $months;
    }

    private function getTopReagentsData($dateRange, $warehouseId = null, $categoryId = null)
    {
        $query = $this->consumption($categoryId, $warehouseId)->whereBetween('date', [$dateRange['start'], $dateRange['end']]);

        return $query->select(
            'reagent_id',
            'reagent_name',
            DB::raw('SUM(quantity_used) as consumption'),
            DB::raw('COUNT(*) as records')
        )
            ->with(['item' => fn ($q) => $q->withTrashed()->select('id', 'unit_id')->with('unit:id,code')])
            ->groupBy('reagent_id', 'reagent_name')
            ->orderByDesc('records')
            ->orderByDesc('consumption')
            ->limit(20)
            ->get()
            ->map(function ($item) {
                return [
                    'id' => $item->reagent_id,
                    'name' => $item->reagent_name,
                    'unit' => $item->item?->unit?->code,
                    'consumption' => (float) $item->consumption,
                    'records' => (int) $item->records,
                ];
            });
    }

    /** @param array{start:Carbon,end:Carbon} $dateRange */
    private function getConsumptionHistory(array $dateRange, ?int $categoryId = null, ?int $warehouseId = null): Collection
    {
        $base = $this->consumption($categoryId, $warehouseId);
        $history = (clone $base)->with(['item:id,code,unit_id', 'item.unit:id,code', 'warehouse:id,name', 'batch:id,batch_number'])
            ->whereBetween('date', [$dateRange['start'], $dateRange['end']])
            ->orderByDesc('date')->orderByDesc('id')->limit(50)->get();
        if ($history->isEmpty()) {
            return collect();
        }

        $ids = $history->pluck('reagent_id')->unique();
        $positions = $this->positions($categoryId, $warehouseId)->whereIn('inventory.item_id', $ids)
            ->select('inventory.item_id', 'inventory.warehouse_id', 'inventory.min_stock_level', 'inventory.qty_available')
            ->selectRaw(InventoryAvailability::usableSql().' AS usable_quantity')
            ->get()->keyBy(fn (Inventory $stock): string => $stock->item_id.'_'.$stock->warehouse_id);
        $days = collect(range(6, 0))->map(fn (int $offset): string => today()->subDays($offset)->toDateString());
        $recent = $base->whereIn('reagent_id', $ids)->whereBetween('date', [$days->first(), $days->last()])
            ->select('reagent_id', 'warehouse_id', 'date')->selectRaw('SUM(quantity_used) AS total')
            ->groupBy('reagent_id', 'warehouse_id', 'date')->get()
            ->groupBy(fn (ReagentConsumption $usage): string => $usage->reagent_id.'_'.$usage->warehouse_id);

        return $history->map(function (ReagentConsumption $usage) use ($positions, $days, $recent): array {
            $key = $usage->reagent_id.'_'.$usage->warehouse_id;
            $position = $positions->get($key);
            $byDay = $recent->get($key, collect())->keyBy(fn (ReagentConsumption $event): string => $event->date->toDateString());
            $sparkline = $days->map(fn (string $date): float => (float) ($byDay->get($date)?->total ?? 0));
            $daily = $sparkline->sum() / 7;
            $remaining = $daily > 0 && $position ? (int) floor($position->usable_quantity / $daily) : null;

            return [
                ...$usage->only('id', 'date', 'reagent_name', 'used_by', 'remarks', 'item', 'warehouse', 'batch'),
                'quantity_used' => (float) $usage->quantity_used, 'current_stock' => $position?->usable_quantity ?? 0,
                'physical_stock' => $position?->qty_available ?? 0, 'min_level' => $position?->min_stock_level ?? 0,
                'sparkline' => $sparkline->all(), 'daily_avg' => $daily, 'days_remaining' => $remaining,
                'predicted_out_date' => $remaining !== null && $remaining <= 36500 ? today()->addDays($remaining)->toDateString() : null,
            ];
        });
    }

    /** @return Builder<Inventory> */
    private function positions(?int $categoryId, ?int $warehouseId): Builder
    {
        return $this->catalogue->stock($this->laboratoryAccess->activeLabId(), request()->user())
            ->whereHas('item')->whereHas('warehouse')
            ->when($warehouseId, fn (Builder $q) => $q->where('inventory.warehouse_id', $warehouseId))
            ->when($categoryId, fn (Builder $q) => $q->whereHas('item', fn (Builder $item) => $item->where('category_id', $categoryId)));
    }

    /** @return Builder<ReagentConsumption> */
    private function consumption(?int $categoryId, ?int $warehouseId): Builder
    {
        return $this->catalogue->consumptions($this->laboratoryAccess->activeLabId(), request()->user())->unreversed()
            ->when($warehouseId, fn (Builder $q) => $q->where('warehouse_id', $warehouseId))
            ->when($categoryId, fn (Builder $q) => $q->whereHas('item', fn (Builder $item) => $item->withTrashed()->where('category_id', $categoryId)));
    }

    /** @param array{start:Carbon,end:Carbon} $dateRange
     * @return array<string,mixed> */
    private function getMetrics(array $dateRange, ?int $categoryId = null, ?int $warehouseId = null): array
    {
        $lab = $this->laboratoryAccess->activeLabId();
        $reader = request()->user();
        $today = today()->toDateString();
        $soon = today()->addDays(30)->toDateString();
        $positions = $this->positions($categoryId, $warehouseId)
            ->join('i_items', 'inventory.item_id', '=', 'i_items.id')
            ->join('i_warehouses', 'inventory.warehouse_id', '=', 'i_warehouses.id')
            ->join('item_categories', 'i_items.category_id', '=', 'item_categories.id')
            ->select('inventory.id', 'inventory.qty_available', 'inventory.reorder_point', 'inventory.min_stock_level',
                'i_items.name', 'i_warehouses.name as warehouse_name', 'item_categories.inventory_type')
            ->selectRaw('inventory.qty_available * COALESCE(i_items.standard_cost, i_items.last_purchase_price, 0) as value')
            ->selectRaw(InventoryAvailability::usableSql().' AS usable_quantity')
            ->selectRaw('LEAST(i_items.reagent_expiry_date, (SELECT MIN(lot.expiry_date) FROM i_inventory_batches lot
                WHERE lot.inventory_id = inventory.id AND lot.qty_remaining > 0 AND lot.expiry_date >= ?)) AS next_expiry', [$today])
            ->orderBy('i_items.name')->orderBy('inventory.id')->get();
        $reorder = $positions->filter(fn (Inventory $stock): bool => $stock->usable_quantity > 0 && $stock->usable_quantity <= $stock->reorder_point);
        $critical = $positions->filter(fn (Inventory $stock): bool => $stock->usable_quantity <= 0);
        $expiring = $positions->filter(fn (Inventory $stock): bool => $stock->qty_available > 0 && $stock->next_expiry >= $today
            && $stock->next_expiry <= $soon)->sortBy('next_expiry');
        $usage = $this->consumption($categoryId, $warehouseId);
        $days = (int) $dateRange['start']->diffInDays($dateRange['end']) + 1;
        $totals = fn (Carbon $start, Carbon $end): ReagentConsumption => (clone $usage)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('COUNT(*) AS records, COALESCE(SUM(quantity_used), 0) AS quantity')->first();
        $selected = $totals($dateRange['start'], $dateRange['end']);
        $prior = $totals($dateRange['start']->copy()->subDays($days), $dateRange['start']->copy()->subDay());
        $monthly = $totals(today()->startOfMonth(), today());
        $current = (float) $selected->quantity;
        $previous = (float) $prior->quantity;
        $name = fn (Inventory $stock): string => $stock->name.' · '.$stock->warehouse_name;
        $supplierPerformance = $reader->can('view_isuppliers') ? $this->getSupplierPerformanceData($categoryId, $warehouseId) : collect();

        return [
            'totalConsumption' => (float) $current,
            'monthlyConsumption' => (float) $monthly->quantity,
            'usageRecords' => (int) $selected->records, 'monthlyRecords' => (int) $monthly->records,
            'recordsPerDay' => round($selected->records / max(1, $days), 2),
            'recordsChange' => $prior->records > 0 ? round(($selected->records - $prior->records) / $prior->records * 100, 1) : null,
            'reviewPositions' => $positions->filter(fn (Inventory $stock): bool => $stock->usable_quantity <= $stock->reorder_point
                || $stock->usable_quantity <= $stock->min_stock_level || $stock->usable_quantity < $stock->qty_available
                || ($stock->next_expiry && $stock->next_expiry <= $soon))->count(),
            'dailyAverage' => round($current / max(1, $days), 4),
            'usageChange' => $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : 0,
            'reorderAlerts' => $reorder->count(), 'criticalAlerts' => $critical->count(), 'expiringAlerts' => $expiring->count(),
            'minimumAlerts' => $positions->filter(fn (Inventory $stock): bool => $stock->usable_quantity <= $stock->min_stock_level)->count(),
            'lotSummary' => $this->lots->monitor($lab, $reader, ['category' => $categoryId, 'warehouse' => $warehouseId]),
            'inventoryValue' => (float) $positions->sum('value'),
            'reagentsValue' => (float) $positions->where('inventory_type', 'material')->sum('value'),
            'equipmentValue' => (float) $positions->where('inventory_type', 'equipment')->sum('value'),
            'itemsNeedingCalibration' => $this->catalogue->items($lab, $reader)->equipment()
                ->when($categoryId, fn (Builder $q) => $q->where('category_id', $categoryId))
                ->when($warehouseId, fn (Builder $q) => $q->whereHas('inventory', fn (Builder $p) => $p->where('warehouse_id', $warehouseId)))
                ->whereDate('next_calibration_date', '<=', $today)->count(),
            'alertDetails' => [
                'reorder' => $reorder->take(5)->map($name)->values(),
                'expiring' => $expiring->take(5)->map(fn (Inventory $stock): string => $name($stock).' · '.Carbon::parse($stock->next_expiry)->format('d/m/Y'))->values(),
                'critical' => $critical->take(5)->map($name)->values(),
            ],
            'total_items' => $positions->count(),
            'supplierPerformance' => $supplierPerformance->map(fn ($item): array => [
                'supplier' => $item->supplier, 'on_time_rate' => (float) $item->on_time_rate, 'avg_delay' => (float) $item->avg_delay,
            ])->all(),
        ];
    }

    public function exportChart(Request $request)
    {
        $request->validate([
            'chartType' => 'required|in:consumption,stock,monthly,topReagents',
            'format' => 'required|in:png,pdf,csv',
        ]);

        $data = $this->fetchAnalyticsData($request->all());
        $filename = 'chart_export_'.time().'.'.$request->format;

        switch ($request->format) {
            case 'pdf':
                $pdf = PDF::loadView('exports.chart', [
                    'chartType' => $request->chartType,
                    'data' => $data,
                    'filters' => $request->all(),
                    'settings' => app(GeneralSettings::class),
                    'generated_at' => now(),
                ]);

                return $pdf->download($filename);

            case 'csv':
                $csvData = $this->convertToCsv($data, $request->chartType);

                return response($csvData)
                    ->header('Content-Type', 'text/csv')
                    ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');

            default:
                // For PNG, you would need a server-side chart generation library
                // This is a placeholder - you might want to use something like mPDF with charts
                return response()->json(['message' => 'A exportação para PNG ainda não está disponível.'], 501);
        }
    }

    private function convertToCsv($data, $chartType)
    {
        $rows = [];

        switch ($chartType) {
            case 'consumption':
                $rows[] = ['Date', 'Quantity'];
                foreach ($data['consumptionTrend'] as $item) {
                    $rows[] = [$item['date'], $item['quantity']];
                }
                break;

            case 'stock':
                $rows[] = ['Category', 'Quantity'];
                foreach ($data['stockDistribution'] as $item) {
                    $rows[] = [$item['category'], $item['quantity']];
                }
                break;

            case 'monthly':
                $rows[] = ['Month', 'Current Year', 'Previous Year'];
                foreach ($data['monthlyComparison'] as $item) {
                    $rows[] = [$item['month'], $item['current'], $item['previous']];
                }
                break;

            case 'topReagents':
                $rows[] = ['Reagent', 'Consumption'];
                foreach ($data['topReagents'] as $item) {
                    $rows[] = [$item['name'], $item['consumption']];
                }
                break;
        }

        $output = fopen('php://temp', 'w');
        foreach ($rows as $row) {
            fputcsv($output, $row);
        }
        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return $csv;
    }

    public function generateReport(Request $request, InventoryAnalyticsReport $report): SymfonyResponse
    {
        $input = $request->validate([
            'reportType' => 'required|in:consumption,stock,expiry,calibration,comprehensive',
            'search' => ['nullable', 'string', 'max:100'],
            'format' => 'required|in:pdf,excel,csv',
            'dateRange' => ['nullable', 'in:7d,30d,90d,1y,custom'],
            'startDate' => ['nullable', 'date_format:Y-m-d'],
            'endDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'categoryId' => ['nullable', 'integer', 'min:1'],
            'warehouseId' => ['nullable', 'integer', 'min:1'],
        ]);
        $lab = $this->laboratoryAccess->activeLabId();
        $period = $this->getDateRange($input['dateRange'] ?? '30d', $input['startDate'] ?? null, $input['endDate'] ?? null);
        $table = $report->table($lab, $request->user(), $input, $period);
        $filename = $input['reportType'].'_report_'.now()->format('Y-m-d');
        $export = new InventoryReportExport($table['columns'], $table['rows']);

        return match ($input['format']) {
            'excel' => Excel::download($export, $filename.'.xlsx'),
            'csv' => response($export->csv())
                ->header('Content-Type', 'text/csv')
                ->header('Content-Disposition', 'attachment; filename="'.$filename.'.csv"'),
            'pdf' => PdfResponse::download(PDF::loadView('reports.inventory-export', [
                ...$table, 'search' => $input['search'] ?? null, 'generated_at' => now()->format('d/m/Y H:i'), 'generated_by' => $request->user()->name,
                'lab_name' => VAPLab::whereKey($lab)->value('name'),
            ], [], ['format' => 'A4', 'orientation' => 'L', 'setAutoTopMargin' => 'stretch', 'autoMarginPadding' => 4]), $filename.'.pdf'),
        };
    }

    public function createProcurementDraft(Request $request, CreateRestockOrders $restock): RedirectResponse
    {
        $scope = $request->validate([
            'categoryId' => ['nullable', 'integer', 'min:1'], 'warehouseId' => ['nullable', 'integer', 'min:1'],
        ]);
        ['orders' => $orders, 'incomplete' => $incomplete, 'blocked' => $blocked] = $restock->execute(
            $request->user()->id, $this->laboratoryAccess->activeLabId(), $scope['categoryId'] ?? null, $scope['warehouseId'] ?? null
        );

        $message = match (true) {
            $orders === 1 => 'Foi criado 1 pedido pendente. Reveja-o nos pedidos de compra.',
            $orders > 1 => "Foram criados {$orders} pedidos pendentes, um por fornecedor. Reveja-os nos pedidos de compra.",
            $incomplete !== [] || $blocked !== [] => 'Nenhum pedido foi criado.',
            default => 'Não há artigos por repor: nenhum está no nível mínimo, ou já têm um pedido em aberto.',
        };
        if ($incomplete !== []) {
            $message .= ' Sem fornecedor ou unidade: '.$this->nameList($incomplete).'.';
        }
        if ($blocked !== []) {
            $message .= ' Fornecedores bloqueados pela avaliação: '.$this->nameList($blocked).'.';
        }

        return back()->with('toast', [
            'type' => match (true) {
                $incomplete !== [] || $blocked !== [] => 'warning',
                $orders > 0 => 'success',
                default => 'info',
            },
            'title' => 'Reposição de existências',
            'message' => $message,
        ]);
    }

    /** @param list<string> $names */
    private function nameList(array $names): string
    {
        $more = count($names) - 5;

        return implode(', ', array_slice($names, 0, 5)).($more > 0 ? " e mais {$more}" : '');
    }

    private function getSupplierPerformanceData(?int $categoryId, ?int $warehouseId): Collection
    {
        return DB::table('i_order_details as od')
            ->join('i_orders as o', 'od.order_id', '=', 'o.id')
            ->join('i_suppliers as s', 'o.supplier_id', '=', 's.id')
            ->where('o.lab_id', $this->laboratoryAccess->activeLabId())
            ->whereIn('od.item_id', $this->catalogue->items($this->laboratoryAccess->activeLabId(), request()->user())
                ->when($categoryId, fn (Builder $q) => $q->where('category_id', $categoryId))->select('id'))
            ->when($warehouseId, fn ($q) => $q->where('od.warehouse_id', $warehouseId))
            ->whereNull('o.deleted_at')->whereNull('od.deleted_at')
            ->whereNotNull('od.actual_date')
            ->whereNotNull('od.expected_date')
            ->select(
                's.name as supplier',
                DB::raw('COUNT(od.id) as total_deliveries'),
                // Calculate percentage of items received on or before expected date
                DB::raw('SUM(CASE WHEN od.actual_date <= od.expected_date THEN 1 ELSE 0 END) * 100.0 / COUNT(od.id) as on_time_rate'),
                // Calculate average days of delay
                DB::raw('AVG(od.actual_date - od.expected_date) as avg_delay')
            )
            ->groupBy('s.id', 's.name')
            ->orderBy('on_time_rate', 'desc')
            ->get();
    }

    public function getDashboardSummary()
    {
        $stock = Inventory::query()->fromSub($this->positions(null, null)
            ->select('inventory.*')->selectRaw(InventoryAvailability::usableSql().' as usable_quantity'), 'inventory');
        $critical = (clone $stock)->where('usable_quantity', '<=', 0)->count();
        $toOrder = $stock->where('usable_quantity', '>', 0)->whereColumn('usable_quantity', '<=', 'reorder_point')->count();

        // Active orders that are past their expected_date
        $delayedOrders = InventoryOrderDetail::where('lab_id', $this->laboratoryAccess->activeLabId())
            ->whereHas('order', fn ($query) => $query->whereNotIn('status', ['CANCELLED', 'RECEIVED']))
            ->whereNotIn('status', ['CANCELLED', 'RECEIVED'])
            ->where('expected_date', '<', today())
            ->whereNull('actual_date')
            ->count();

        return response()->json([
            'critical' => $critical,
            'toOrder' => $toOrder,
            'delayed' => $delayedOrders,
        ]);
    }
}
