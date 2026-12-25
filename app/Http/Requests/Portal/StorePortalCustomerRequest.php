<?php

namespace App\Http\Requests\Portal;

use App\Http\Requests\ComplaintWorkRequest;
use App\Models\Complaint;
use App\Models\CustomerRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePortalCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->guard('portal')->check() && ! $this->session()->has('impersonate');
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('request_type') === 'analysis_request') {
            $this->merge([
                'title' => $this->input('title') ?? 'Pedido de análises',
                'description' => $this->input('description') ?? 'Solicito a análise das amostras de acordo com os perfis seleccionados.',
            ]);
        }
    }

    public function rules(): array
    {
        $correction = $this->routeIs('portal.requests.revise');

        return [
            ...($this->input('request_type') === 'complaint' ? [
                'complaint_submission' => ['nullable', 'uuid'],
                'complaint_category' => ['sometimes', 'required', Rule::in(array_keys(Complaint::CATEGORIES))],
                'subject_reference' => ['nullable', 'string', 'max:255'],
                'subject_request_id' => ['nullable', 'integer', 'min:1'],
                'expected_outcome' => ['nullable', 'string', 'max:2000'],
                ...ComplaintWorkRequest::attachments(),
            ] : ['attachment_files' => ['prohibited']]),
            'revision' => $correction ? ['required', 'string', 'size:64'] : ['prohibited'],
            'invitation' => $correction ? ['prohibited'] : ['nullable', 'required_without:destination_lab_id', 'uuid'],
            'destination_lab_id' => $correction ? ['prohibited'] : ['nullable', 'required_without:invitation', 'integer', 'min:1'],
            'lab_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'warehouse_id' => ['prohibited'],
            'status' => ['prohibited'],
            'answered' => ['prohibited'],
            'request_type' => ['required', 'string', Rule::in($correction ? ['analysis_request'] : array_column(CustomerRequest::PORTAL_SERVICES, 'type'))],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'email' => ['required', 'email', 'max:255'],
            'contact' => ['required', 'string', 'max:255'],
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high'])],
            'preferred_date' => ['nullable', 'date', 'after_or_equal:today'],
            'category_id' => ['bail', 'nullable', 'integer', Rule::exists('customer_request_categories', 'id')->whereNull('deleted_at')],
            'details' => ['nullable', 'array:sample_name,matrix,matrix_id,product_name,product_id,lot,packaging,packaging_id,quantity,notes,collection_required,requested_profiles,samples,collection_location,collection_address,collection_contact_name,collection_contact_phone,preferred_time_window,items,document_reference,document_type,invoice_reference,certificate_reference'],
            'details.sample_name' => ['nullable', 'string', 'max:255'],
            'details.matrix' => ['nullable', 'string', 'max:255'],
            'details.matrix_id' => ['bail', 'nullable', 'integer', Rule::exists('matrixes', 'id')->whereNull('deleted_at')],
            'details.product_name' => ['nullable', 'string', 'max:255'],
            'details.product_id' => ['bail', 'nullable', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')->where('is_control_material', false)],
            'details.lot' => ['nullable', 'string', 'max:255'],
            'details.packaging' => ['nullable', 'string', 'max:255'],
            'details.packaging_id' => ['bail', 'nullable', 'integer', Rule::exists('packaging_categories', 'id')->whereNull('deleted_at')],
            'details.quantity' => ['nullable', 'string', 'max:255'],
            'details.notes' => ['nullable', 'string', 'max:2000'],
            'details.collection_required' => ['nullable', 'boolean'],
            'details.requested_profiles' => ['nullable', 'array', 'list'],
            'details.requested_profiles.*' => ['bail', 'integer', 'distinct', Rule::exists('profiles', 'id')->whereNull('deleted_at')],
            'details.samples' => ['nullable', 'array', 'list'],
            'details.samples.*' => ['array:sample_name,product_name,product_id,matrix,matrix_id,lot,packaging,packaging_id,quantity,notes'],
            'details.samples.*.sample_name' => ['nullable', 'string', 'max:255'],
            'details.samples.*.product_name' => ['nullable', 'string', 'max:255'],
            'details.samples.*.product_id' => ['bail', 'nullable', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')->where('is_control_material', false)],
            'details.samples.*.matrix' => ['nullable', 'string', 'max:255'],
            'details.samples.*.matrix_id' => ['bail', 'nullable', 'integer', Rule::exists('matrixes', 'id')->whereNull('deleted_at')],
            'details.samples.*.lot' => ['nullable', 'string', 'max:255'],
            'details.samples.*.packaging' => ['nullable', 'string', 'max:255'],
            'details.samples.*.packaging_id' => ['bail', 'nullable', 'integer', Rule::exists('packaging_categories', 'id')->whereNull('deleted_at')],
            'details.samples.*.quantity' => ['nullable', 'string', 'max:255'],
            'details.samples.*.notes' => ['nullable', 'string', 'max:2000'],
            'details.collection_location' => ['nullable', 'string', 'max:255'],
            'details.collection_address' => ['nullable', 'string', 'max:500'],
            'details.collection_contact_name' => ['nullable', 'string', 'max:255'],
            'details.collection_contact_phone' => ['nullable', 'string', 'max:255'],
            'details.preferred_time_window' => ['nullable', 'string', 'max:255'],
            'details.items' => ['nullable', 'array', 'list'],
            'details.items.*' => ['array:name,quantity,lot'],
            'details.items.*.name' => ['nullable', 'string', 'max:255'],
            'details.items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'details.items.*.lot' => ['nullable', 'string', 'max:255'],
            'details.document_reference' => ['nullable', 'string', 'max:255'],
            'details.document_type' => ['nullable', 'string', 'max:255'],
            'details.invoice_reference' => ['nullable', 'string', 'max:255'],
            'details.certificate_reference' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function after(): array
    {
        return [
            function ($validator): void {
                $requestType = $this->input('request_type');
                $details = $this->input('details') ?? [];
                if (! is_array($details) || $validator->errors()->has('details')) {
                    return;
                }

                if ($requestType === 'analysis_request' && blank($details['requested_profiles'] ?? null)) {
                    $validator->errors()->add('details.requested_profiles', 'Seleccione pelo menos uma análise solicitada.');
                }

                if ($requestType === 'analysis_request') {
                    $hasSingleSampleDetails = filled($details['sample_name'] ?? null)
                        || filled($details['product_name'] ?? null)
                        || filled($details['matrix'] ?? null);

                    $samples = collect($details['samples'] ?? []);
                    foreach ($samples as $index => $sample) {
                        if (is_array($sample) && blank($sample['sample_name'] ?? null) && blank($sample['lot'] ?? null)) {
                            $validator->errors()->add("details.samples.{$index}.sample_name", 'Indique o nome ou o lote da amostra na linha '.($index + 1).'.');
                        }
                    }

                    if (! $hasSingleSampleDetails && empty($details['product_id']) && $samples->isEmpty()) {
                        $validator->errors()->add('details.sample_name', 'Informe pelo menos uma amostra ou carregue um lote de amostras.');
                    }
                }

                if ($requestType === 'collection_request') {
                    if (blank($details['collection_location'] ?? null) && blank($details['collection_address'] ?? null)) {
                        $validator->errors()->add('details.collection_location', 'Informe o local ou endereço pretendido para a colheita.');
                    }

                    if (blank($details['items'] ?? null)) {
                        $validator->errors()->add('details.items', 'Adicione pelo menos um item para a colheita.');
                    }
                }

                if ($requestType === 'complaint' && $this->filled('invitation') && $this->filled('destination_lab_id')) {
                    $validator->errors()->add('destination_lab_id', 'Escolha o laboratório ou o convite para esta reclamação.');
                }
                if ($requestType === 'complaint' && blank($this->input('description'))) {
                    $validator->errors()->add('description', 'Descreva a reclamação para registo formal.');
                }
            },
        ];
    }
}
