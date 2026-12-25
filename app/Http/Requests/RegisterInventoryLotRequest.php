<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterInventoryLotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()?->can('view_inventory') && $this->user()->can('edit_inventory');
    }

    /** @return array<string,array<int,string>> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:1500'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'batch_number' => ['required', 'string', 'max:120'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'min:0.0001', 'max:99999999999999.9999'],
            'expected_loose' => ['required', 'numeric', 'decimal:0,4', 'min:0.0001', 'max:99999999999999.9999'],
            'received_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'is_reference_material' => ['nullable', 'boolean'],
            'quarantine' => ['nullable', 'boolean'],
        ];
    }
}
