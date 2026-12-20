<?php

namespace App\Support\Reports;

use App\Models\Customer;
use App\Models\User;
use App\Models\VAPSampleEntry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The reports there are, who may read each one, and what each one says. */
final class ReportCatalogue
{
    /** @var list<class-string<LaboratoryReport>> */
    public const REPORTS = [
        ActivityReport::class, ConformityReport::class, CertificatesReport::class, CustomerReport::class, CalibrationReport::class,
        QualityReport::class, QualityControlReport::class, EquipmentReport::class, StockReport::class, CommercialReport::class,
    ];

    public function __construct(private readonly Container $container) {}

    /** @return Collection<string, LaboratoryReport> */
    public function all(): Collection
    {
        return collect(self::REPORTS)->map(fn (string $report): LaboratoryReport => $this->container->make($report))->keyBy(fn (LaboratoryReport $report): string => $report->key());
    }

    /** @return Collection<string, LaboratoryReport> */
    public function for(User $reader): Collection
    {
        return $this->all()->filter(fn (LaboratoryReport $report): bool => $report->allows($reader));
    }

    public function find(User $reader, string $key): LaboratoryReport
    {
        $report = $this->all()->get($key) ?? throw new HttpException(404, 'Não existe esse relatório.');
        abort_unless($report->allows($reader), 403);

        return $report;
    }

    /** @return array<string, mixed> */
    public function run(LaboratoryReport $report, ReportScope $scope): array
    {
        $customer = null;
        if ($report->needsCustomer()) {
            $customer = $this->customers($scope->labId)->firstWhere('id', $scope->customerId) ?? throw new HttpException(422, 'Escolha um cliente deste laboratório.');
        }
        $sheet = new ReportSheet;
        $report->write($sheet, $scope);

        return [
            'key' => $report->key(), 'title' => $report->title(), 'question' => $report->question(), 'customer' => $customer,
            'period' => $scope->period->toArray(), 'compared' => $scope->period->before()->toArray(),
            'made_at' => now()->toIso8601String(), ...$sheet->toArray(),
        ];
    }

    /** @return Collection<int, array{id: int, name: string}> The customers whose samples this laboratory received. */
    public function customers(int $labId): Collection
    {
        return Customer::query()->withTrashed()->whereIn('id', VAPSampleEntry::query()->where('lab_id', $labId)->whereNotNull('customer_id')->select('customer_id'))
            ->orderBy('name')->get(['id', 'name'])->toBase()->map(fn (Customer $customer): array => $customer->only(['id', 'name']));
    }
}
