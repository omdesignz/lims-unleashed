<?php

namespace App\Support;

use App\Http\Requests\MediaStudioUploadRequest;
use Closure;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

final class StudioLayoutValidation
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function rules(array $data): array
    {
        $this->checkBudget($data);
        $cssColorRule = 'regex:'.ReportStudioCssEscaper::COLOR;
        $cssPositionRule = 'regex:'.ReportStudioCssEscaper::POSITION;
        $image = ['bail', 'nullable', 'string', $this->mediaReference(2048)];
        $hexColor = $this->chartElement('color');

        return [
            'layout_schema' => 'nullable|array',
            'layout_schema.first_page_header_html' => 'nullable|string',
            'layout_schema.default_header_html' => 'nullable|string',
            'layout_schema.footer_html' => 'nullable|string',
            'layout_schema.styles_css' => 'nullable|string',
            'layout_schema.variable_catalog' => 'nullable|array|list|max:500',
            'layout_schema.variable_catalog.*.value' => 'nullable|string|max:255',
            'layout_schema.variable_catalog.*.label' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks' => 'nullable|array|list|max:500',
            'layout_schema.canvas_blocks.*' => 'required|array',
            'layout_schema.canvas_blocks.*.id' => 'nullable|string|max:100|distinct:strict',
            'layout_schema.canvas_blocks.*.title' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.surface' => 'nullable|string|max:100|in:content,first_page_header_html,default_header_html,footer_html',
            'layout_schema.canvas_blocks.*.block_kind' => 'nullable|string|in:rich_text,signature,image,stamp,qr_code,chart_snapshot',
            'layout_schema.canvas_blocks.*.content_html' => 'nullable|string',
            'layout_schema.canvas_blocks.*.image_url' => $image,
            'layout_schema.canvas_blocks.*.image_alt' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.image_fit' => 'nullable|string|in:cover,contain,auto',
            'layout_schema.canvas_blocks.*.image_position' => ['nullable', 'string', 'max:50', $cssPositionRule],
            'layout_schema.canvas_blocks.*.qr_content' => 'nullable|string|max:2048',
            'layout_schema.canvas_blocks.*.qr_label' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.qr_foreground_color' => ['nullable', 'string', 'max:255', $hexColor],
            'layout_schema.canvas_blocks.*.qr_background_color' => ['nullable', 'string', 'max:255', $hexColor],
            'layout_schema.canvas_blocks.*.qr_error_correction' => 'nullable|in:low,medium,quartile,high',
            'layout_schema.canvas_blocks.*.qr_margin' => 'nullable|integer|min:0|max:32',
            'layout_schema.canvas_blocks.*.chart_title' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.chart_caption' => 'nullable|string|max:1000',
            'layout_schema.canvas_blocks.*.chart_svg' => 'nullable|string',
            'layout_schema.canvas_blocks.*.chart_image_url' => ['bail', 'nullable', 'string', $this->mediaReference(65535)],
            'layout_schema.canvas_blocks.*.chart_type' => 'nullable|in:bar,line,doughnut',
            'layout_schema.canvas_blocks.*.chart_labels' => ['nullable', $this->chartList('labels')],
            'layout_schema.canvas_blocks.*.chart_labels.*' => 'nullable|string|max:120',
            'layout_schema.canvas_blocks.*.chart_values' => ['nullable', $this->chartList('values')],
            'layout_schema.canvas_blocks.*.chart_values.*' => ['nullable', $this->chartElement('values')],
            'layout_schema.canvas_blocks.*.chart_colors' => ['nullable', $this->chartList('colors')],
            'layout_schema.canvas_blocks.*.chart_colors.*' => ['nullable', $this->chartElement('colors')],
            'layout_schema.canvas_blocks.*.chart_primary_color' => ['nullable', 'string', 'max:255', $hexColor],
            'layout_schema.canvas_blocks.*.chart_background_color' => ['nullable', 'string', 'max:255', $hexColor],
            'layout_schema.canvas_blocks.*.chart_show_values' => 'sometimes|boolean',
            'layout_schema.canvas_blocks.*.x' => 'nullable|numeric|min:0|max:100',
            'layout_schema.canvas_blocks.*.y' => 'nullable|numeric|min:0|max:100',
            'layout_schema.canvas_blocks.*.width' => 'nullable|numeric|min:1|max:100',
            'layout_schema.canvas_blocks.*.min_height' => 'nullable|numeric|min:0|max:4000',
            'layout_schema.canvas_blocks.*.z_index' => 'nullable|numeric|min:0|max:999',
            'layout_schema.canvas_blocks.*.padding' => 'nullable|numeric|min:0|max:400',
            'layout_schema.canvas_blocks.*.background_color' => ['nullable', 'string', 'max:100', $cssColorRule],
            'layout_schema.canvas_blocks.*.background_image' => $image,
            'layout_schema.canvas_blocks.*.background_image_fit' => 'nullable|string|in:cover,contain,auto',
            'layout_schema.canvas_blocks.*.background_image_position' => ['nullable', 'string', 'max:50', $cssPositionRule],
            'layout_schema.canvas_blocks.*.overlay_color' => ['nullable', 'string', 'max:100', $cssColorRule],
            'layout_schema.canvas_blocks.*.overlay_opacity' => 'nullable|numeric|min:0|max:1',
            'layout_schema.canvas_blocks.*.text_color' => ['nullable', 'string', 'max:100', $cssColorRule],
            'layout_schema.canvas_blocks.*.border_width' => 'nullable|numeric|min:0|max:40',
            'layout_schema.canvas_blocks.*.border_color' => ['nullable', 'string', 'max:100', $cssColorRule],
            'layout_schema.canvas_blocks.*.border_radius' => 'nullable|numeric|min:0|max:2000',
            'layout_schema.canvas_blocks.*.opacity' => 'nullable|numeric|min:0.05|max:1',
            'layout_schema.canvas_blocks.*.text_align' => 'nullable|string|in:left,center,right,justify',
            'layout_schema.canvas_blocks.*.font_size' => 'nullable|numeric|min:8|max:72',
            'layout_schema.canvas_blocks.*.line_height' => 'nullable|numeric|min:0.8|max:3',
            'layout_schema.canvas_blocks.*.signature_label' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.signature_name' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.signature_title' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.signature_image' => $image,
            'layout_schema.canvas_blocks.*.signature_image_fit' => 'nullable|string|in:cover,contain,auto',
            'layout_schema.canvas_blocks.*.signature_image_position' => ['nullable', 'string', 'max:50', $cssPositionRule],
            'layout_schema.canvas_blocks.*.signature_image_width' => 'nullable|numeric|min:24|max:360',
            'layout_schema.canvas_blocks.*.signature_image_height' => 'nullable|numeric|min:16|max:240',
            'layout_schema.canvas_blocks.*.signature_line_style' => 'nullable|string|in:solid,dashed',
            'layout_schema.canvas_blocks.*.signature_align' => 'nullable|string|in:left,center,right',
            'layout_schema.canvas_blocks.*.signature_show_date' => 'sometimes|boolean',
            'layout_schema.canvas_blocks.*.signature_date_label' => 'nullable|string|max:255',
            'layout_schema.canvas_blocks.*.is_locked' => 'sometimes|boolean',
            'layout_schema.canvas_blocks.*.page_scope' => 'nullable|string|in:first,all,following,specific',
            'layout_schema.canvas_blocks.*.flow_with_text' => 'sometimes|boolean',
            'layout_schema.canvas_blocks.*.page_number' => 'nullable|integer|min:1|max:999',
            'layout_schema.background_image_path' => $image,
            'layout_schema.page_background_color' => ['nullable', 'string', 'max:50', $cssColorRule],
            'layout_schema.background_size' => 'nullable|string|in:cover,contain,auto',
            'layout_schema.background_position' => ['nullable', 'string', 'max:50', $cssPositionRule],
            'layout_schema.background_repeat' => 'nullable|string|in:no-repeat,repeat,repeat-x,repeat-y',
            'layout_schema.table_header_background' => ['nullable', 'string', 'max:50', $cssColorRule],
            'layout_schema.table_header_text_color' => ['nullable', 'string', 'max:50', $cssColorRule],
            'layout_schema.table_border_color' => ['nullable', 'string', 'max:50', $cssColorRule],
            'layout_schema.table_font_size' => 'nullable|numeric|min:8|max:16',
            'layout_schema.table_cell_padding' => 'nullable|numeric|min:2|max:24',
            'layout_schema.table_summary_background' => ['nullable', 'string', 'max:50', $cssColorRule],
            'layout_schema.table_summary_text_color' => ['nullable', 'string', 'max:50', $cssColorRule],
            'layout_schema.table_summary_muted_color' => ['nullable', 'string', 'max:50', $cssColorRule],
            'export_settings' => 'nullable|array',
            'export_settings.paper_size' => 'nullable|string|in:A4,Letter,Legal,custom',
            'export_settings.custom_page_width' => 'nullable|required_if:export_settings.paper_size,custom|numeric|min:50|max:2000',
            'export_settings.custom_page_height' => 'nullable|required_if:export_settings.paper_size,custom|numeric|min:50|max:2000',
            'export_settings.orientation' => 'nullable|string|in:P,L',
            'export_settings.margin_top' => 'nullable|numeric|min:0|max:200',
            'export_settings.margin_right' => 'nullable|numeric|min:0|max:200',
            'export_settings.margin_bottom' => 'nullable|numeric|min:0|max:200',
            'export_settings.margin_left' => 'nullable|numeric|min:0|max:200',
            'export_settings.first_page_margin_top' => 'nullable|numeric|min:0|max:250',
        ];
    }

    public function validatePlacement(Validator $validator): void
    {
        $data = $validator->getData();
        $blocks = data_get($data, 'layout_schema.canvas_blocks', []);
        if (! is_array($blocks)) {
            return;
        }
        foreach ($blocks as $index => $block) {
            if (is_array($block) && ($block['surface'] ?? 'content') === 'content'
                && ($block['page_scope'] ?? null) === 'specific' && blank($block['page_number'] ?? null)) {
                $validator->errors()->add("layout_schema.canvas_blocks.{$index}.page_number", 'Indique a página específica onde este objecto deve aparecer no PDF.');
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function checkBudget(array $data): void
    {
        foreach (['canvas_blocks', 'variable_catalog'] as $field) {
            $value = data_get($data, 'layout_schema.'.$field);
            if (is_array($value) && count($value) > 500) {
                throw ValidationException::withMessages(['layout_schema.'.$field => 'A lista não pode exceder 500 entradas.']);
            }
        }
        $blocks = data_get($data, 'layout_schema.canvas_blocks', []);
        if (! is_array($blocks)) {
            return;
        }
        $total = 0;
        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }
            foreach (['chart_labels', 'chart_values', 'chart_colors'] as $field) {
                $value = $block[$field] ?? null;
                $entries = is_array($value) ? count($value) : (is_string($value) ? count(StudioChart::split($value)) : 0);
                $total += $entries;
                if ($entries > 1000 || $total > 10000) {
                    throw ValidationException::withMessages(["layout_schema.canvas_blocks.{$index}.{$field}" => 'O gráfico excede o limite de entradas do modelo.']);
                }
                if (is_array($value) && ! array_is_list($value)) {
                    throw ValidationException::withMessages(["layout_schema.canvas_blocks.{$index}.{$field}" => 'Os dados do gráfico devem ser uma lista ordenada.']);
                }
            }
        }
    }

    private function chartList(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            if (is_array($value)) {
                return;
            }

            if (! is_string($value)) {
                $fail('Os dados do gráfico devem ser texto ou uma lista.');

                return;
            }

            $validate = $this->chartElement($field);
            foreach (StudioChart::split($value) as $item) {
                if (! $validate($attribute, $item, $fail)) {
                    return;
                }
            }
        };
    }

    private function chartElement(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): bool {
            if ($value === null || $value === '') {
                return true;
            }

            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                $fail('Este valor deve ser texto ou um número simples.');

                return false;
            }

            $item = trim((string) $value);
            if ($field === 'labels') {
                if (mb_strlen($item) <= 120) {
                    return true;
                }
                $fail('Cada etiqueta do gráfico deve ter no máximo 120 caracteres.');
            } elseif ($this->isStudioPlaceholder($item)) {
                return true;
            } elseif ($field === 'values') {
                $number = str_replace(',', '.', $item);
                if (is_numeric($number) && is_finite((float) $number)) {
                    return true;
                }
                $fail('Os valores do gráfico devem ser numéricos ou variáveis do estúdio.');
            } elseif (preg_match('/^#[0-9a-fA-F]{6}$/', $item) === 1) {
                return true;
            } else {
                $fail($field === 'colors'
                    ? 'A paleta do gráfico deve conter apenas cores HEX no formato #RRGGBB ou variáveis do estúdio.'
                    : 'A cor deve ser HEX no formato #RRGGBB ou uma variável do estúdio.');
            }

            return false;
        };
    }

    private function mediaReference(int $urlLimit): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($urlLimit): void {
            $value = trim($value);
            if (str_starts_with(strtolower(substr($value, 0, 5)), 'data:')) {
                $limit = MediaStudioUploadRequest::MAX_KILOBYTES * 1024;
                if (strlen($value) > 4 * intdiv($limit + 2, 3) + 64) {
                    $fail('A imagem excede o limite de '.($limit / 1048576).' MB.');

                    return;
                }

                if (! preg_match('/\Adata:(image\/[a-z+]+);base64,/i', $value, $parts)) {
                    $fail('Apenas imagens em base64 são permitidas.');

                    return;
                }

                $type = strtolower($parts[1]);
                $type = $type === 'image/jpg' ? 'image/jpeg' : $type;
                $bytes = base64_decode(substr($value, strlen($parts[0])), true);
                if (! isset(MediaStudioUploadRequest::FORMATS[$type]) || $bytes === false || $bytes === '') {
                    $fail('A imagem não tem um formato de estúdio válido.');
                } elseif (strlen($bytes) > $limit) {
                    $fail('A imagem excede o limite de '.($limit / 1048576).' MB.');
                }

                return;
            }

            if (mb_strlen($value) > $urlLimit) {
                $fail("O endereço da imagem não pode exceder {$urlLimit} caracteres.");

                return;
            }
            if ($value === '' || $this->isStudioPlaceholder($value)) {
                return;
            }

            if (preg_match('/[\x00-\x1F\x7F<>"\']/', $value) === 1) {
                $fail('A referência de media do estúdio contém caracteres inseguros.');

                return;
            }

            if (filter_var($value, FILTER_VALIDATE_URL)) {
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

                if (in_array($scheme, ['http', 'https'], true)) {
                    return;
                }
            }

            if (preg_match('/\A\/?(?:storage|images)\/[A-Za-z0-9._~!$&()*+,;=:@%\/-]+\z/', $value) === 1) {
                return;
            }

            $fail('A referência de media do estúdio deve apontar para uma imagem pública segura, URL HTTP(S), data URI de imagem ou variável do estúdio.');
        };
    }

    private function isStudioPlaceholder(string $value): bool
    {
        $value = trim($value);

        return preg_match('/^\{\{\s*[A-Za-z_][A-Za-z0-9_.-]*\s*\}\}$/', $value) === 1
            || preg_match('/^\{\s*[A-Za-z_][A-Za-z0-9_.-]*\s*\}$/', $value) === 1;
    }
}
