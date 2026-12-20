<?php

namespace App\Http\Requests;

use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in(array_keys(ReportPeriod::PRESETS))],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->filled('from') && CarbonImmutable::parse($this->input('from'))->addYears(ReportPeriod::LONGEST_YEARS)->lt($this->input('to'))) {
                $validator->errors()->add('to', 'Escolha até '.ReportPeriod::LONGEST_YEARS.' anos de cada vez.');
            }
        }];
    }

    public function period(): ReportPeriod
    {
        return $this->filled('from') ? ReportPeriod::between($this->validated('from'), $this->validated('to')) : ReportPeriod::preset($this->validated('period') ?? 'last_month');
    }

    public function scope(int $labId): ReportScope
    {
        return new ReportScope($this->user(), $labId, $this->period(), $this->filled('customer_id') ? $this->integer('customer_id') : null);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'period.in' => 'Escolha um dos períodos da lista.', 'from.*' => 'Indique a data inicial.', 'to.after_or_equal' => 'A data final não pode ser anterior à inicial.',
            'to.before_or_equal' => 'A data final não pode ser futura.', 'to.*' => 'Indique a data final.',
        ];
    }
}
