<?php

namespace App\Exports;

use App\Enums\InventoryCategoryType;
use App\Models\InventoryItem;
use App\Services\InventoryCatalogueRead;
use App\Support\EquipmentStatus;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

class InventoryItemsExport extends StringValueBinder implements FromCollection, WithCustomValueBinder, WithHeadings, WithMapping
{
    /**
     * @param  list<string>  $inventoryTypes
     * @param  array<string,mixed>  $filters
     */
    public function __construct(
        private readonly int $labId,
        private readonly array $inventoryTypes,
        private readonly ?string $startDate = null,
        private readonly ?string $endDate = null,
        private readonly ?int $categoryId = null,
        private readonly array $filters = [],
        private readonly bool $withMaintenance = false,
        private readonly ?int $actorId = null,
    ) {
        $this->setNumericConversion(false)->setNullConversion(false);
    }

    private function includesEquipment(): bool
    {
        return in_array(InventoryCategoryType::EQUIPMENT->value, $this->inventoryTypes, true);
    }

    /**
     * Define the collection of data to be exported.
     */
    public function collection(): Collection
    {
        $query = InventoryItem::forLaboratory($this->labId)
            ->whereHas('category', fn ($category) => $category->withTrashed()->whereIn('inventory_type', $this->inventoryTypes));

        $filters = $this->filters;
        if ($this->categoryId !== null) {
            $filters['category_id'] = $this->categoryId;
        }
        app(InventoryCatalogueRead::class)->filterItems($query, $this->labId, $filters, $this->withMaintenance && $this->includesEquipment(), $this->actorId);

        if ($this->startDate && $this->endDate) {
            $query->whereDate('created_at', '>=', $this->startDate)->whereDate('created_at', '<=', $this->endDate);
        }
        if ($this->includesEquipment()) {
            $query->with([EquipmentStatus::SUMMARY, 'equipmentControl.owner:id,name']);
        }

        $query->with([
            'status',
            'packagingType',
            'category' => fn ($category) => $category->withTrashed(),
            'unit',
            'type',
            'supplier',
            'user',
        ]);

        return $query->orderBy('name')->orderBy('id')->get();
    }

    /**
     * Define the headings for the Excel columns.
     */
    public function headings(): array
    {
        return [
            'ID',
            trans('gestlab.general.labels.iitems.name'),
            trans('gestlab.general.labels.iitems.brand'),
            trans('gestlab.general.labels.iitems.location'),
            trans('gestlab.general.labels.iitems.model'),
            trans('gestlab.general.labels.iitems.software'),
            trans('gestlab.general.labels.iitems.firmware'),
            trans('gestlab.general.labels.iitems.internal_code'),
            trans('gestlab.general.labels.iitems.range'),
            trans('gestlab.general.labels.iitems.precision'),
            trans('gestlab.general.labels.iitems.resolution'),
            trans('gestlab.general.labels.iitems.description'),
            trans('gestlab.general.labels.iitems.obs'),
            trans('gestlab.general.labels.iitems.code'),
            trans('gestlab.general.labels.iitems.barcode'),
            trans('gestlab.general.labels.iitems.reorder_qty'),
            trans('gestlab.general.labels.iitems.packed_weight'),
            trans('gestlab.general.labels.iitems.packed_weight_unit'),
            trans('gestlab.general.labels.iitems.packed_height'),
            trans('gestlab.general.labels.iitems.packed_height_unit'),
            trans('gestlab.general.labels.iitems.packed_width'),
            trans('gestlab.general.labels.iitems.packed_width_unit'),
            trans('gestlab.general.labels.iitems.packed_depth'),
            trans('gestlab.general.labels.iitems.packed_depth_unit'),
            trans('gestlab.general.labels.iitems.refrigerated'),
            trans('gestlab.general.labels.iitems.status_id'),
            trans('gestlab.general.labels.iitems.has_safety_documentation'),
            trans('gestlab.general.labels.iitems.packaging_type_id'),
            trans('gestlab.general.labels.iitems.category_id'),
            trans('gestlab.general.labels.iitems.unit_id'),
            trans('gestlab.general.labels.iitems.type_id'),
            trans('gestlab.general.labels.iitems.lot'),
            trans('gestlab.general.labels.iitems.supplier_id'),
            trans('gestlab.general.labels.iitems.serial_number'),
            trans('gestlab.general.labels.iitems.last_calibration_date'),
            trans('gestlab.general.labels.iitems.next_calibration_date'),
            trans('gestlab.general.labels.iitems.reagent_open_date'),
            trans('gestlab.general.labels.iitems.reagent_expiry_date'),
            trans('gestlab.general.labels.iitems.user_id'),
            trans('gestlab.general.labels.iitems.created_at'),
            trans('gestlab.general.labels.iitems.updated_at'),
            ...$this->equipmentHeadings(),
        ];
    }

    /** @return list<string> */
    private function equipmentHeadings(): array
    {
        return $this->includesEquipment() ? [
            'Estado de utilização', 'Uso autorizado', 'Responsável pelo equipamento', 'Crítico', 'Impacto por avaliar',
            'Decisão de calibração', 'Revisão metrológica', 'Última verificação conforme', 'Próxima verificação',
            ...($this->withMaintenance ? ['Próxima intervenção'] : []),
        ] : [];
    }

    /** @return list<string|null> */
    private function equipmentValues(InventoryItem $row): array
    {
        if ($row->category?->inventory_type !== InventoryCategoryType::EQUIPMENT) {
            return array_fill(0, count($this->equipmentHeadings()), null);
        }
        $status = EquipmentStatus::summary($row);
        $control = $row->equipmentControl;

        return [
            $status['label'], $status['ready'] ? 'Sim' : 'Não', $control?->owner?->name,
            $control ? ($status['critical'] ? 'Sim' : 'Não') : null,
            $control?->impact_required ? 'Sim' : 'Não',
            match ($control?->calibration_disposition) {
                'approved' => 'Aprovada', 'pending' => 'Por decidir', 'rejected' => 'Reprovada', 'voided' => 'Certificado anulado',
                default => $control?->calibration_required ? 'Por documentar' : null,
            },
            $row->metrology_review_due_at?->toDateString(),
            $control?->verified_on?->toDateString(), $status['due_on'],
            ...($this->withMaintenance ? [$row->next_service_date] : []),
        ];
    }

    /**
     * Map the data from the collection to the Excel row format.
     *
     * @param  mixed  $row
     */
    public function map($row): array
    {
        return [
            $row->id,
            $row->name,
            $row->brand,
            $row->location,
            $row->model,
            $row->software,
            $row->firmware,
            $row->internal_code,
            $row->range,
            $row->precision,
            $row->resolution,
            $row->description,
            $row->obs,
            $row->code,
            $row->barcode,
            $row->reorder_qty,
            $row->packed_weight,
            $row->packed_weight_unit,
            $row->packed_height,
            $row->packed_height_unit,
            $row->packed_width,
            $row->packed_width_unit,
            $row->packed_depth,
            $row->packed_depth_unit,
            $row->refrigerated ? 'SIM' : 'Não',
            $row->status->name ?? null,
            $row->has_safety_documentation ? 'SIM' : 'Não',
            $row->packagingType->name ?? null,
            $row->category->name ?? null,
            $row->unit->name ?? null,
            $row->type->name ?? null,
            $row->lot,
            $row->supplier->name ?? null,
            $row->serial_number,
            $row->last_calibration_date,
            $row->category?->inventory_type === InventoryCategoryType::EQUIPMENT && EquipmentStatus::pendingCalibration($row) ? null : $row->next_calibration_date,
            $row->reagent_open_date,
            $row->reagent_expiry_date,
            $row->user->name ?? null,
            $row->created_at,
            $row->updated_at,
            ...$this->equipmentValues($row),
        ];
    }
}
