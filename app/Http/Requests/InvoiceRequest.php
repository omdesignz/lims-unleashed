<?php

namespace App\Http\Requests;

use App\Services\QuoteAuthoringData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permission = match ($this->route()->getName()) {
            'invoices.store' => 'add_invoices',
            'importcertificates.issueInvoice' => 'view_import_certificates',
            'exportcertificates.issueInvoice' => 'view_export_certificates',
        };

        return $this->user()?->can('add_invoices') && $this->user()->can($permission);
    }

    /** @return array<string, mixed> */
    public function rules(QuoteAuthoringData $pricing): array
    {
        $rules = [
            ...$pricing->rules(),
            'type_id' => ['required', 'integer', Rule::exists('invoice_categories', 'id')->whereNull('deleted_at')],
            'invoiceable_id' => ['missing'],
            'invoiceable_type' => ['missing'],
            'amount_due' => ['missing'],
            'paid_date' => ['missing'],
            'inv_no' => ['missing'],
        ];

        if ($this->routeIs('invoices.store')) {
            return $rules + [
                'certificate_id' => ['missing'],
                'assign_lab_code' => ['sometimes', 'boolean'],
                'labcode_id' => ['exclude_unless:assign_lab_code,true', 'required', 'integer', 'min:1'],
            ];
        }

        return [
            ...$rules,
            'certificate_id' => ['required', 'integer', 'min:1'],
            'items.*.catalog_type' => ['required', 'in:paid_service'],
            'items.*.collection_product_id' => ['prohibited'],
            'use_matrix_price' => ['required', 'declined'],
            'is_service' => ['required', 'accepted'],
        ];
    }
}
