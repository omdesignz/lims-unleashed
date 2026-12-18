<?php

namespace App\Http\Requests;

use App\Support\ChromePdfSupport;
use App\Support\ReportStudioDefaultTemplates;
use App\Support\StudioLayoutValidation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Spatie\Browsershot\Browsershot;

class ReportStudioTemplateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|\Closure|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'studio_type' => ['required', Rule::in(ReportStudioDefaultTemplates::supportedTypes())],
            'renderer' => ['required', Rule::in(['internal', 'chrome', 'browsershot', 'canva'])],
            'status' => ['required', Rule::in(['draft', 'active', 'archived'])],
            'is_default' => ['sometimes', 'boolean'],
            'theme_preset' => ['nullable', 'string', 'max:100'],
            'canva_design_url' => ['nullable', 'url', 'max:2048'],
            'description' => ['nullable', 'string', 'max:5000'],
            ...app(StudioLayoutValidation::class)->rules($this->all()),
            'layout_schema.body_html' => ['nullable', 'string'],
            'layout_schema.sections' => ['nullable', 'array'],
            // The fields of a free-form document: each key is a token of its template.
            'layout_schema.custom_fields' => ['nullable', 'array', 'max:40'],
            'layout_schema.custom_fields.*.key' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{1,39}\z/', 'distinct', Rule::notIn(ReportStudioDefaultTemplates::reservedCustomTokens())],
            'layout_schema.custom_fields.*.label' => ['required', 'string', 'max:120'],
            'layout_schema.custom_fields.*.type' => ['required', Rule::in(['text', 'long_text', 'date', 'number'])],
            'layout_schema.custom_fields.*.sample' => ['nullable', 'string', 'max:2000'],
            'layout_schema.custom_fields.*.required' => ['nullable', 'boolean'],
            'layout_schema.document_font_family' => ['nullable', 'string', 'max:150'],
            'layout_schema.canvas_blocks.*.asset_id' => ['nullable', 'string', 'max:100'],
            'layout_schema.canvas_blocks.*.asset_label' => ['nullable', 'string', 'max:255'],
            'layout_schema.canvas_blocks.*.asset_source' => ['nullable', 'string', 'max:255'],
            'layout_schema.canvas_blocks.*.asset_mime_type' => ['nullable', 'string', 'max:255'],
            'layout_schema.canvas_blocks.*.asset_size' => ['nullable', 'numeric', 'min:0'],
            'layout_schema.canvas_blocks.*.rotation_deg' => ['nullable', 'numeric', 'min:-45', 'max:45'],
            'layout_schema.canvas_blocks.*.shadow_preset' => ['nullable', Rule::in(['none', 'soft', 'elevated', 'stamp', 'glow'])],
            'layout_schema.canvas_blocks.*.is_hidden' => ['sometimes', 'boolean'],
            'layout_schema.show_canvas_grid' => ['sometimes', 'boolean'],
            'layout_schema.show_canvas_rulers' => ['sometimes', 'boolean'],
            'layout_schema.snap_to_grid' => ['sometimes', 'boolean'],
            'layout_schema.snap_grid_size' => ['nullable', 'numeric', 'min:1', 'max:24'],
            'layout_schema.page_safe_area' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_default' => $this->boolean('is_default'),
            'layout_schema' => $this->input('layout_schema', []),
            'export_settings' => $this->input('export_settings', []),
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $renderer = $this->input('renderer');

            $chrome = app(ChromePdfSupport::class);
            if ($renderer === 'chrome' && ! $chrome->installed) {
                $validator->errors()->add(
                    'renderer',
                    'O renderizador Chrome requer o pacote opcional chrome-php/chrome e um Chrome/Chromium disponível no servidor.'
                );
            }

            if ($renderer === 'chrome' && $chrome->binary !== null && ! $chrome->executable) {
                $validator->errors()->add(
                    'renderer',
                    'O binário Chrome configurado para gerar PDFs não existe ou não é executável: '.$chrome->binary
                );
            }

            if ($renderer === 'browsershot' && ! class_exists(Browsershot::class)) {
                $validator->errors()->add(
                    'renderer',
                    'O renderizador Browsershot requer o pacote opcional spatie/browsershot, Node e Chrome/Chromium no servidor.'
                );
            }

            app(StudioLayoutValidation::class)->validatePlacement($validator);
        });
    }
}
