<?php

namespace App\Support;

use App\Models\VAPProposalTemplate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidationValidator;

class ProposalTemplateValidation
{
    private const FIELDS = ['name', 'category', 'description', 'theme_preset', 'is_active', 'content', 'layout_schema', 'export_settings'];

    public function __construct(private StudioLayoutValidation $layout) {}

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function rules(array $data, ?VAPProposalTemplate $template = null, bool $preview = false): array
    {
        $rules = [
            'name' => $preview ? ['nullable', 'string', 'max:255'] : ['required', 'string', 'max:255', Rule::unique(VAPProposalTemplate::class, 'name')->ignore($template?->id)],
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:5000',
            'theme_preset' => 'nullable|string|max:100',
            'is_active' => 'sometimes|boolean',
            'content' => $preview ? ['nullable', 'string'] : ['required', 'string'],
            ...$this->layout->rules($data),
            'layout_schema.document_font_family' => 'nullable|string|max:160',
        ];

        $nestedKeys = function (string $prefix) use ($rules): array {
            $keys = [];
            foreach (array_keys($rules) as $field) {
                if (str_starts_with($field, $prefix)) {
                    $key = substr($field, strlen($prefix));
                    if (! str_contains($key, '.')) {
                        $keys[] = $key;
                    }
                }
            }

            return $keys;
        };
        $rules['layout_schema'] = ['nullable', 'array:'.implode(',', $nestedKeys('layout_schema.'))];
        $rules['export_settings'] = ['nullable', 'array:'.implode(',', $nestedKeys('export_settings.'))];
        $rules['layout_schema.variable_catalog.*'] = ['required', 'array:value,label'];
        $rules['layout_schema.canvas_blocks.*'] = ['required', 'array:'.implode(',', $nestedKeys('layout_schema.canvas_blocks.*.'))];

        return $rules;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validate(array $data, ?VAPProposalTemplate $template = null, bool $preview = false): array
    {
        $validator = Validator::make($data, $this->rules($data, $template, $preview));
        $validator->after($this->after());

        return $this->normalize($validator->validate());
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function validateImport(array $data): array
    {
        $rules = $this->rules($data);
        $rules['name'] = ['required', 'string', 'max:255'];
        $validator = Validator::make($data, $rules);
        $validator->after($this->after());

        return $this->normalize($validator->validate());
    }

    /** @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    public function normalize(array $validated): array
    {
        if (array_key_exists('is_active', $validated)) {
            $validated['is_active'] = (bool) $validated['is_active'];
        }
        if (array_key_exists('category', $validated) && $validated['category'] === null) {
            $validated['category'] = 'general';
        }
        if (is_array($validated['layout_schema'] ?? null)) {
            foreach (['canvas_blocks', 'variable_catalog'] as $field) {
                if (array_key_exists($field, $validated['layout_schema']) && $validated['layout_schema'][$field] === null) {
                    $validated['layout_schema'][$field] = [];
                }
            }
        }

        return $validated;
    }

    /** @param list<string> $transportFields */
    public function after(array $transportFields = []): \Closure
    {
        return function (ValidationValidator $validator) use ($transportFields): void {
            $data = $validator->getData();
            foreach (array_diff(array_keys($data), [...self::FIELDS, ...$transportFields]) as $field) {
                $validator->errors()->add((string) $field, 'Este campo não pode ser alterado neste formulário.');
            }
            $this->layout->validatePlacement($validator);
        };
    }
}
