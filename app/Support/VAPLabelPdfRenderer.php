<?php

namespace App\Support;

use App\Models\VAPLabel;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use RuntimeException;
use Spatie\LaravelPdf\Facades\Pdf as SpatiePdf;
use Throwable;

class VAPLabelPdfRenderer
{
    public function __construct(private readonly LabelStudioLogoSource $logoSource) {}

    /**
     * What a label's QR code or barcode encodes: the label's own content (a
     * URL, a fixed code, or placeholders filled from its source), otherwise
     * the source's code. Null when neither gives a value.
     *
     * @param  'qr'|'barcode'  $code
     * @param  array<string, mixed>|null  $source
     */
    public function codeContent(VAPLabel $label, string $code, ?array $source, LabelStudioSourceResolver $resolver): ?string
    {
        $own = trim((string) ($code === 'qr' ? $label->qr_code_content : $label->barcode_content));
        $own = $own !== '' && $source ? $resolver->renderContent($own, $source) : $own;

        if ($own !== '' && preg_match('/\{[a-z_]+\}/', $own) !== 1) {
            return $own;
        }

        $fromSource = data_get($source, $code === 'qr' ? 'qr_content' : 'barcode_content');

        return filled($fromSource) ? (string) $fromSource : null;
    }

    /**
     * What one label prints: its text and codes filled from a record. The
     * label's own record is used unless another is given; a label that already
     * carries its record's values goes back to the text as it was written.
     *
     * @param  array<string, mixed>|null  $source
     * @return array{label: VAPLabel, content: string, qr_content: ?string, barcode_content: ?string}
     */
    public function entry(VAPLabel $label, LabelStudioSourceResolver $resolver, ?array $source = null): array
    {
        $own = $resolver->resolve(data_get($label->template_data, 'source_type'), data_get($label->template_data, 'source_id'), (int) $label->lab_id);
        if ($source === null) {
            return [
                'label' => $label,
                'content' => $own ? $resolver->renderContent((string) $label->content, $own) : (string) $label->content,
                'qr_content' => $this->codeContent($label, 'qr', $own, $resolver),
                'barcode_content' => $this->codeContent($label, 'barcode', $own, $resolver),
            ];
        }

        // Codes saved from the label's own record must not travel to another one.
        $unfilled = $label->replicate();
        foreach (['qr' => 'qr_code_content', 'barcode' => 'barcode_content'] as $code => $field) {
            if ($own && $label->{$field} === data_get($own, $code.'_content')) {
                $unfilled->{$field} = null;
            }
        }

        return [
            'label' => $label,
            'content' => $resolver->renderContent((string) (data_get($label->template_data, 'content_template') ?: $label->content), $source),
            'qr_content' => $this->codeContent($unfilled, 'qr', $source, $resolver),
            'barcode_content' => $this->codeContent($unfilled, 'barcode', $source, $resolver),
        ];
    }

    /**
     * @return array{content: string, renderer: string}
     */
    public function renderPreview(VAPLabel $label, LabelStudioSourceResolver $resolver): array
    {
        $entry = $this->entry($label, $resolver);
        $entry['qr_content'] ??= 'LAB-'.strtoupper(Str::random(8));
        $entry['barcode_content'] ??= 'BAR-'.strtoupper(Str::random(6));

        return $this->render([$entry], ['width' => (float) $label->width + 10, 'height' => (float) $label->height + 10, 'margin' => 5.0, 'spacing' => 0.0, 'columns' => 1, 'rows' => 1, 'start_at' => 1], true, 'preview-etiqueta.pdf');
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     * @param  array<string, mixed>  $options
     * @return array{content: string, renderer: string}
     */
    public function renderLabels(VAPLabel $label, array $data, array $options, LabelStudioSourceResolver $resolver): array
    {
        $own = $this->entry($label, $resolver);
        $source = $resolver->resolve(data_get($label->template_data, 'source_type'), data_get($label->template_data, 'source_id'), (int) $label->lab_id);
        $entries = array_map(fn (array $item): array => [
            'label' => $label,
            'content' => $source ? $resolver->renderContent((string) $item['content'], $source) : (string) $item['content'],
            'qr_content' => filled($item['qr_content'] ?? null) ? (string) $item['qr_content'] : $own['qr_content'],
            'barcode_content' => filled($item['barcode_content'] ?? null) ? (string) $item['barcode_content'] : $own['barcode_content'],
        ], array_values($data));

        return $this->renderSheet($entries, [
            ...$options,
            'columns' => 1,
            'rows' => max(1, min(100, (int) data_get($options, 'labels_per_page', 1))),
            'spacing' => (float) data_get($options, 'margin', 5),
            'start_at' => 1,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     * @param  array<string, mixed>  $options
     * @return array{content: string, renderer: string}
     */
    public function renderBatch(VAPLabel $label, array $data, array $options): array
    {
        $entries = array_map(fn (array $item): array => [
            'label' => $label,
            'content' => (string) $item['content'],
            'qr_content' => filled($item['qr_content'] ?? null) ? (string) $item['qr_content'] : null,
            'barcode_content' => filled($item['barcode_content'] ?? null) ? (string) $item['barcode_content'] : null,
        ], array_values($data));

        return $this->renderSheet($entries, ['columns' => 2, 'rows' => 4, ...$options, 'margin' => 10, 'start_at' => 1]);
    }

    /**
     * Labels of any size on the chosen paper, in the order given.
     *
     * @param  list<array{label: VAPLabel, content: string, qr_content: ?string, barcode_content: ?string}>  $entries
     * @param  array<string, mixed>  $options
     * @return array{content: string, renderer: string}
     */
    public function renderSheet(array $entries, array $options): array
    {
        $sizes = array_map(fn (array $entry): array => [(float) $entry['label']->width, (float) $entry['label']->height], $entries);

        return $this->render($entries, LabelSheet::paper($sizes, $options), (bool) data_get($options, 'include_cutouts', true) && data_get($options, 'page_size') !== 'Label', 'etiquetas.pdf');
    }

    /**
     * @param  list<array{label: VAPLabel, content: string, qr_content: ?string, barcode_content: ?string}>  $entries
     * @param  array{width: float, height: float, margin: float, spacing: float, columns: int, rows: int, start_at: int}  $paper
     * @return array{content: string, renderer: string}
     */
    private function render(array $entries, array $paper, bool $cutouts, string $filename): array
    {
        $places = LabelSheet::place(array_map(fn (array $entry): array => [(float) $entry['label']->width, (float) $entry['label']->height], $entries), $paper);
        $pages = [];
        foreach ($entries as $index => $entry) {
            $pages[$places[$index]['page']][] = [...$this->prepare($entry), ...$places[$index]];
        }
        $data = ['pages' => $pages, 'paper' => $paper, 'cutouts' => $cutouts];

        if (! app(ChromePdfSupport::class)->available) {
            return ['content' => $this->renderWithMpdf($data), 'renderer' => 'mpdf'];
        }

        try {
            return ['content' => $this->renderWithChrome($data, $filename), 'renderer' => 'chrome'];
        } catch (Throwable) {
            return ['content' => $this->renderWithMpdf($data), 'renderer' => 'mpdf-fallback'];
        }
    }

    /**
     * @param  array{label: VAPLabel, content: string, qr_content: ?string, barcode_content: ?string}  $entry
     * @return array{label: VAPLabel, content: string, parts: array<string, array<string, float>>, text: array<string, float>, unreadable: string, images: array<string, string>}
     */
    private function prepare(array $entry): array
    {
        $label = $entry['label'];
        $parts = LabelSheet::parts($label);
        $barcode = $label->has_barcode && filled($entry['barcode_content']) ? Code128::png($entry['barcode_content']) : null;

        return [
            'label' => $label,
            'content' => $entry['content'],
            'parts' => $parts,
            'text' => LabelSheet::textBox((float) $label->width, (float) $label->height, $parts),
            // Accents cannot be encoded in Code 128; the value prints as text instead.
            'unreadable' => $label->has_barcode && $barcode === null ? (string) $entry['barcode_content'] : '',
            'images' => array_filter([
                'qr' => $label->has_qr_code && filled($entry['qr_content']) ? $this->qrCodeImage($entry['qr_content']) : null,
                'barcode' => $barcode,
                'logo' => isset($parts['logo']) ? $this->logoSource->resolve($label->logo_path) : null,
            ]),
        ];
    }

    /**
     * @param  array{pages: array<int, list<array<string, mixed>>>, paper: array<string, mixed>, cutouts: bool}  $data
     */
    private function renderWithChrome(array $data, string $filename): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'vap-labels-');

        if (! $temporaryPath) {
            throw new RuntimeException('Não foi possível preparar ficheiro temporário para etiquetas.');
        }

        $path = $temporaryPath.'.pdf';

        try {
            unlink($temporaryPath);

            SpatiePdf::view('PDFs.labels.sheet', [...$data, 'chrome' => true])
                ->driver('chrome')
                ->paperSize((float) $data['paper']['width'], (float) $data['paper']['height'], 'mm')
                ->margins(0, 0, 0, 0, 'mm')
                ->name($filename)
                ->save($path);

            return file_get_contents($path) ?: '';
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @param  array{pages: array<int, list<array<string, mixed>>>, paper: array<string, mixed>, cutouts: bool}  $data
     */
    private function renderWithMpdf(array $data): string
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => [$data['paper']['width'], $data['paper']['height']],
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_header' => 0,
            'margin_footer' => 0,
        ]);
        $mpdf->WriteHTML(view('PDFs.labels.sheet', [...$data, 'chrome' => false])->render());

        return $mpdf->Output('', 'S');
    }

    private function qrCodeImage(string $content): string
    {
        $qrCode = new QrCode(
            data: $content,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 300,
            margin: 10,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            foregroundColor: new Color(0, 0, 0),
            backgroundColor: new Color(255, 255, 255),
        );

        $result = (new PngWriter)->write($qrCode);

        return $result->getDataUri();
    }
}
