<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Models\Profile;
use App\Models\RawMaterialPlan;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveRawMaterialPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()?->can('view_samples') && $this->user()->can('edit_iitems');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'active' => ['required', 'boolean'],
            'product_id' => ['bail', 'required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'customer_id' => ['bail', 'required', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'warehouse_id' => ['bail', 'required', 'integer', Rule::exists('warehouses', 'id')
                ->where('customer_id', filter_var($this->input('customer_id'), FILTER_VALIDATE_INT) ?: 0)->whereNull('deleted_at')],
            'profile_ids' => ['required', 'array', 'min:1', 'max:50'],
            'profile_ids.*' => ['bail', 'required', 'integer', 'distinct'],
            'material_category' => ['required', Rule::in(RawMaterialPlan::CATEGORIES)],
            'sampling_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<int, Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $profiles = Product::with('matrix')->find($this->integer('product_id'))?->matrix?->profiles()
                ->whereKey($this->input('profile_ids'))->with(['type:id,department_id', 'activeParameters:id'])->get() ?? collect();
            if ($profiles->count() !== count($this->input('profile_ids'))) {
                $validator->errors()->add('profile_ids', 'Os perfis devem pertencer à matriz do produto escolhido.');
            } elseif ($profiles->contains(fn (Profile $profile): bool => ! $profile->type?->department_id || $profile->activeParameters->isEmpty())) {
                $validator->errors()->add('profile_ids', 'Cada perfil precisa de um departamento e de, pelo menos, um parâmetro activo.');
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'product_id' => 'produto', 'customer_id' => 'entidade', 'warehouse_id' => 'local', 'profile_ids' => 'perfis analíticos',
            'material_category' => 'categoria', 'sampling_notes' => 'instruções de colheita',
        ];
    }
}
