<?php

namespace App\Http\Requests;

use App\Models\InventoryItemWarehouse;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordInventoryCountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && ($this->user()?->can('edit_inventory') ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'warehouse_id' => ['required', 'integer', Rule::exists((new InventoryItemWarehouse)->getTable(), 'id')->where('lab_id', $access->activeLabId())->whereNull('deleted_at')],
            'lines' => ['required', 'array', 'min:1', 'max:300'],
            'lines.*.inventory_id' => ['required', 'integer', 'min:1'],
            'lines.*.batch_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.expected' => ['required', 'numeric', 'decimal:0,4'],
            'lines.*.counted' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:99999999999999'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.required' => 'Conte pelo menos um item antes de terminar.',
            'lines.max' => 'Registe no máximo 300 itens de cada vez.',
            'lines.*.counted.*' => 'Indique a quantidade contada, zero ou mais, com até quatro casas decimais.',
        ];
    }
}
