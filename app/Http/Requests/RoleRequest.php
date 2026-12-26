<?php

namespace App\Http\Requests;

use App\Models\Role;
use App\Services\StaffAccountAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RoleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (! $this->user()) {
            return false;
        }
        app(StaffAccountAccess::class)->authorizeSystem($this->user(), $this->isMethod('post') ? 'add_roles' : 'edit_roles');

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        if ($this->isMethod('post')) {
            $rules = [
                'name' => 'required|string|max:255|unique:roles,name',
                'label' => 'nullable|string|max:255',
                'guard_name' => ['sometimes', 'required', Rule::in(['web', 'portal'])],
                'permissions' => 'nullable|array',
                'permissions.*' => 'integer|exists:permissions,id',
            ];
        } else {
            $rules = [
                'name' => [
                    'required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($this->route('role')),
                    // Access to the whole system hangs on this name.
                    Rule::when(Role::query()->whereKey($this->route('role'))->value('name') === 'admin', [Rule::in(['admin'])]),
                ],
                'label' => 'nullable|string|max:255',
                'guard_name' => ['sometimes', 'required', Rule::in(['web', 'portal'])],
                'permissions' => 'nullable|array|min:1',
                'permissions.*' => 'integer|exists:permissions,id',

            ];
        }

        return $rules;
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'name' => trans('gestlab.general.labels.roles.name'),
            'label' => trans('gestlab.general.labels.roles.label'),
            'permissions' => trans('gestlab.general.labels.roles.permissions'),
        ];
    }

    /**
     * Configure the validator instance.
     *
     * @param  Validator  $validator
     * @return void
     */
    public function prepareForValidation()
    {
        $this->merge([
            // 'permissions' => collect(request()->permissions)->pluck('value')->toArray(),
        ]);
    }
}
