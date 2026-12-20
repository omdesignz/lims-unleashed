<?php

namespace App\Http\Requests;

use App\Models\VAPLabel;
use App\Services\SampleLaboratoryAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PrintLabelSheetRequest extends FormRequest
{
    /** Beyond this a sheet is a print run, and rendering it blocks the worker. */
    private const MAXIMUM_LABELS = 500;

    /** @var Collection<int, VAPLabel>|null */
    private ?Collection $labels = null;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.label_id' => ['required', 'integer', Rule::exists('labels', 'id')->where('lab_id', app(SampleLaboratoryAccess::class)->activeLabId())],
            'items.*.copies' => ['required', 'integer', 'min:1', 'max:200'],
            'items.*.content' => ['nullable', 'string', 'max:2000'],
            'items.*.source_type' => ['nullable', 'required_with:items.*.source_id', 'in:sample_entry,sample,equipment,reagent,collection_product'],
            'items.*.source_id' => ['nullable', 'required_with:items.*.source_type', 'integer'],
            'page_size' => ['required', 'in:A3,A4,Letter,Legal,Label'],
            'orientation' => ['required', 'in:portrait,landscape'],
            'margin' => ['required', 'numeric', 'min:0', 'max:30'],
            'spacing' => ['required', 'numeric', 'min:0', 'max:30'],
            'columns' => ['nullable', 'integer', 'min:0', 'max:20'],
            'rows' => ['nullable', 'integer', 'min:0', 'max:50'],
            'start_at' => ['nullable', 'integer', 'min:1', 'max:500'],
            'include_cutouts' => ['boolean'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if (collect($this->validated('items'))->sum('copies') > self::MAXIMUM_LABELS) {
                $validator->errors()->add('items', 'Imprima no máximo '.self::MAXIMUM_LABELS.' etiquetas de cada vez.');
            }
            if ($this->input('page_size') === 'Label' && $this->labels()->unique(fn (VAPLabel $label): string => $label->width.'×'.$label->height)->count() > 1) {
                $validator->errors()->add('page_size', 'Um rolo leva etiquetas de um só tamanho. Escolha uma folha ou imprima cada tamanho à parte.');
            }
        }];
    }

    /** @return Collection<int, VAPLabel> */
    public function labels(): Collection
    {
        return $this->labels ??= VAPLabel::query()->whereKey(collect($this->input('items'))->pluck('label_id'))->get()->keyBy('id');
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'items' => 'etiquetas',
            'items.*.label_id' => 'etiqueta',
            'items.*.copies' => 'número de cópias',
            'items.*.source_id' => 'registo',
            'page_size' => 'papel',
            'margin' => 'margem',
            'spacing' => 'espaço entre etiquetas',
            'columns' => 'colunas',
            'rows' => 'linhas',
            'start_at' => 'primeira posição livre',
        ];
    }
}
