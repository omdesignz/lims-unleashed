<?php

namespace App\Http\Requests;

use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** What every write to the quality system asks first: the permission, the laboratory on screen and the version read. */
abstract class QualityRecordRequest extends FormRequest
{
    /** Figures people may write with a decimal comma. */
    protected const FIGURES = [];

    abstract protected function permission(): string;

    /** @return array<string, mixed> What this action takes, besides the context. */
    abstract protected function fields(): array;

    public function authorize(): bool
    {
        return ! $this->session()->has('impersonate') && $this->user()->can($this->permission());
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->only(static::FIGURES))
            ->map(fn (mixed $value): mixed => is_string($value) ? str_replace([' ', ','], ['', '.'], trim($value)) : $value)
            ->map(fn (mixed $value): mixed => $value === '' ? null : $value)->all());
    }

    /** @return array<string, mixed> */
    public function rules(SampleLaboratoryAccess $access): array
    {
        return [
            'context_lab_id' => ['required', 'integer', Rule::in([$access->activeLabId()])],
            'revision' => [Rule::requiredIf(! $this->routeIs('*.store', '*.starter')), 'string', 'size:64'],
            ...($this->isMethod('delete') ? [] : $this->fields()),
        ];
    }

    /** @return array<string, mixed> The fields alone, ready to fill a record with. */
    public function values(): array
    {
        return Arr::except($this->validated(), ['context_lab_id', 'revision']);
    }

    /** @return array<int, mixed> An active person of the laboratory, or whoever already holds the place. */
    protected function member(?int ...$holders): array
    {
        $lab = app(SampleLaboratoryAccess::class)->activeLabId();
        $allowed = app(LaboratoryWorkflowOwnership::class)->eligibleUsers($lab)->pluck('users.id')->merge(array_filter($holders))->all();

        return ['nullable', 'integer', Rule::in($allowed)];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'context_lab_id.in' => 'O laboratório activo mudou. Reabra o registo no laboratório correcto.',
            'revision.required' => 'Reabra a versão actual antes de continuar.',
        ];
    }
}
