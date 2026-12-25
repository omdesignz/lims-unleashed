<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ControlInventoryLotRequest extends FormRequest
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
            'expiry_date' => ['nullable', 'required_if:operation,open', 'date_format:Y-m-d'],
            'opened_on' => ['nullable', 'required_if:operation,open', 'date_format:Y-m-d', 'before_or_equal:today'],
            'evidence' => ['nullable', 'string', 'min:3', 'max:255'],
            'revision' => ['required', 'string', 'size:64'],
            'operation' => ['required', 'in:hold,release,withdraw,report,open,identify_material'],
            'supplier_related' => ['nullable', 'boolean'],
            'severity' => ['required_if:operation,report', 'nullable', 'in:low,medium,high,critical'],
            'title' => ['required_if:operation,report', 'nullable', 'string', 'max:255'],
        ];
    }
}
