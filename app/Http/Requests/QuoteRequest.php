<?php

namespace App\Http\Requests;

use App\Models\Quote;
use App\Services\QuoteAuthoringData;
use App\Services\TradeCertificateData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class QuoteRequest extends FormRequest
{
    private bool $billed = false;

    public function authorize(): bool
    {
        return $this->user()?->can($this->isMethod('post') ? 'add_quotes' : 'edit_quotes') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->replace(app(QuoteAuthoringData::class)->normalize($this->all()));
    }

    /** @return array<string, mixed> */
    public function rules(QuoteAuthoringData $data): array
    {
        if (! $this->isMethod('post')) {
            $record = Quote::query()->findOrFail($this->route('quote'), ['invoice_id', 'converted_to_invoice']);
            $this->billed = $record->invoice_id !== null || $record->converted_to_invoice;
        }

        return $data->rules($this->billed) + [
            'revision' => $this->isMethod('post') || $this->billed ? ['missing'] : ['sometimes', 'string', 'size:64'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return $this->billed ? [
            fn (Validator $validator) => app(TradeCertificateData::class)->rejectLockedFields($validator, $this->all()),
        ] : [];
    }

    public function attributes(): array
    {
        return [
            'customer_id' => trans('gestlab.general.labels.quotes.customer_id'),
            'warehouse_id' => trans('gestlab.general.labels.quotes.warehouse_id'),
            'internal_ref' => trans('gestlab.general.labels.quotes.internal_ref'),
            'obs' => trans('gestlab.general.labels.quotes.obs'),
            'items' => trans('gestlab.general.labels.quotes.items'),
            'items.*.quote_id' => trans('gestlab.general.labels.quotes.quote_id'),
            'items.*.unit_id' => trans('gestlab.general.labels.quotes.unit_id'),
            'items.*.exemption_id' => trans('gestlab.general.labels.quotes.exemption_id'),
            'items.*.discount_id' => trans('gestlab.general.labels.quotes.discount_id'),
            'items.*.item_id' => trans('gestlab.general.labels.quotes.item_id'),
            'items.*.qty' => trans('gestlab.general.labels.quotes.qty'),
            'items.*.unit_price' => trans('gestlab.general.labels.quotes.unit_price'),
            'items.*.total' => trans('gestlab.general.labels.quotes.total'),
            'items.*.discount_percentage' => trans('gestlab.general.labels.quotes.discount_percentage'),
            'items.*.tax_percentage' => trans('gestlab.general.labels.quotes.tax_percentage'),
            'items.*.charge_tax' => trans('gestlab.general.labels.quotes.charge_tax'),
        ];
    }
}
