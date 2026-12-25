<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class IssuePortalServiceInvitationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('add_customer_requests') && ! $this->session()->has('impersonate');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'recipient_email' => ['required', 'email', 'max:255'],
            'details' => ['nullable', 'array:product_id,requested_profiles,packaging_id,collection_required'],
            'details.product_id' => ['required_with:details', 'integer', 'min:1'],
            'details.requested_profiles' => ['required_with:details', 'array', 'list', 'min:1'],
            'details.requested_profiles.*' => ['integer', 'min:1', 'distinct'],
            'details.packaging_id' => ['nullable', 'integer', 'min:1'],
            'details.collection_required' => ['nullable', 'boolean'],
            'analysis_preset' => ['prohibited'],
            'lab_id' => ['prohibited'],
            'warehouse_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'issued_by_id' => ['prohibited'],
            'token' => ['prohibited'],
            'expires_at' => ['prohibited'],
        ];
    }
}
