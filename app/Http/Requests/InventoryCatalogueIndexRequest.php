<?php

namespace App\Http\Requests;

use App\Enums\InventoryCategoryType;
use App\Services\InventoryCatalogueAccess;
use App\Services\InventoryCatalogueRead;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InventoryCatalogueIndexRequest extends FormRequest
{
    public function authorize(InventoryCatalogueAccess $access): bool
    {
        return $access->any($this->user(), 'view');
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...self::filterRules($this->user()->can('view_maintenance_tasks')),
            'archive_state' => ['nullable', Rule::in(['active', 'archived'])],
            'sort_by' => ['nullable', Rule::in(['name', 'created_at', 'reagent_expiry_date', 'next_calibration_date'])],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public static function filterRules(bool $maintenance): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'inventory_type' => ['nullable', Rule::enum(InventoryCategoryType::class)],
            'equipment_filter' => ['nullable', 'prohibited_unless:inventory_type,equipment', Rule::in(['mine', 'unassigned', 'critical', 'impact'])],
            'attention' => ['nullable', Rule::in([...InventoryCatalogueRead::ATTENTION, ...InventoryCatalogueRead::EQUIPMENT_ATTENTION, ...($maintenance ? ['maintenance'] : [])])],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'type_id' => ['nullable', 'integer', 'min:1'],
            'status_id' => ['nullable', 'integer', 'min:1'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
