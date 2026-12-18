import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { nextTick, ref } from 'vue'
import { studioBlockDrag, studioBlockOptions, useStudioBlocks, useStudioPages } from '../../resources/js/Composables/useStudioBlocks.mjs'
import {
  chartSvgPalette,
  generatedStudioChartSvg,
  normalizeStudioChartList,
  normalizedHexColor,
  sanitizeStudioChartSvg,
  splitStudioChartList,
} from '../../resources/js/Support/report-studio-chart-palette.mjs'
import { scopeReportStudioPreviewCss } from '../../resources/js/Support/report-studio-css.mjs'
import {
  interpolateStudioPreviewHtml,
  inlineStudioBlock,
  proposalPreviewBody,
  studioBlockContent,
  isStudioConditionalPlaceholderKey,
  normaliseStudioPreviewHexColor,
  normaliseStudioPreviewPlaceholderToken,
  normalizeStudioPreviewReplacements,
  previewReplacementsByType,
  studioPreviewValueIsTruthy,
  studioThemeColorReplacements,
  studioTemplateTables,
} from '../../resources/js/Support/report-studio-preview-html.mjs'
import { safeCssColorValue, safeCssImageFitValue, safeCssPositionValue, safeCssRepeatValue, escapePreviewHtmlAttribute, escapePreviewHtmlText, safePreviewCssUrl, safePreviewMediaUrl } from '../../resources/js/Support/report-studio-preview-safety.mjs'
import { buildReportStudioPreviewCss } from '../../resources/js/Support/report-studio-preview-styles.mjs'
import { collectFlowBlocks, flowPages, paginateFlow } from '../../resources/js/Support/report-studio-pagination.mjs'
import {
  generatedStudioQrCodeDataUri,
  studioQrCodeErrorCorrectionLevel,
  studioQrCodeMargin,
} from '../../resources/js/Support/report-studio-qr-code.mjs'
import { mediaObjectFit, imagePositionCoordinates, imagePositionStringFromCoordinates } from '../../resources/js/Support/report-studio-image-position.mjs'
import * as Vue from 'vue'
import { mediaAssetDocumentUrl, uploadedStudioAssetKind } from '../../resources/js/Support/report-studio-media-assets.mjs'
import {
  studioPageMargins,
  studioPageDimensions,
  studioPageFormatLabel,
} from '../../resources/js/Support/studio-page.mjs'

const blockEditor = readFileSync(new URL('../../resources/js/Components/report-studio/StudioBlockEditor.vue', import.meta.url), 'utf8')
const proposalStudioWorkbenchSource = readFileSync(new URL('../../resources/js/Components/proposal-template/studio-workbench.vue', import.meta.url), 'utf8')
const reportStudioWorkbenchSource = readFileSync(new URL('../../resources/js/Components/report-studio/studio-workbench.vue', import.meta.url), 'utf8')

test('selecting a studio section reveals the workspace when its navigation is low on the screen', () => {
  const handler = reportStudioWorkbenchSource.match(/function selectStudioPane\([\s\S]*?\n}/)?.[0]
  assert.ok(handler)
  assert.match(reportStudioWorkbenchSource, /@click="selectStudioPane\(pane.value, \$event\)"/)
  const active = ref('setup')
  const window = { innerHeight: 844 }
  const calls = []
  const navigation = {
    getBoundingClientRect: () => ({ bottom: 584 }),
    scrollIntoView: options => calls.push(options),
  }
  const event = { currentTarget: { closest: selector => selector === 'nav' ? navigation : null } }
  const select = new Function('activeStudioPane', 'window', handler + '\nreturn selectStudioPane')(active, window)
  select('compose', event)
  assert.equal(active.value, 'compose')
  assert.deepEqual(calls, [{ block: 'start', behavior: 'instant' }])
  select('compose', event)
  navigation.getBoundingClientRect = () => ({ bottom: 176 })
  select('preview', event)
  assert.equal(active.value, 'preview')
  assert.equal(calls.length, 1)
})

test('scopes document root aliases and complex selector lists', () => {
  const scoped = scopeReportStudioPreviewCss(`
body.pdf-document,
.pdf-document table,
h1:is(.title,.subtitle) {
  color: #143d37;
}
`)

  assert.match(scoped, /\.studio-preview-document,/)
  assert.match(scoped, /\.studio-preview-document table,/)
  assert.match(scoped, /\.studio-preview-document h1:is\(\.title,.subtitle\)/)
  assert.doesNotMatch(scoped, /\.studio-preview-document \.pdf-document/)
})

test('flattens print rules and preserves nested capability rules', () => {
  const scoped = scopeReportStudioPreviewCss(`
@media print {
  .report-table { border: 1px solid #ded3bf; }
  @supports (display: grid) {
    body .summary-grid { display: grid; }
  }
}
`)

  assert.doesNotMatch(scoped, /@media print/)
  assert.match(scoped, /\.studio-preview-document \.report-table\s*\{\s*border:/)
  assert.match(scoped, /@supports \(display: grid\)\s*\{\s*\.studio-preview-document \.summary-grid/)
})

test('does not scope keyframes, font faces, or page rules', () => {
  const css = `
@keyframes rise { from { opacity: 0; } to { opacity: 1; } }
@font-face { font-family: Lab; src: url("data:font/woff2;base64,abc"); }
@page { margin: 10mm; }
`
  const scoped = scopeReportStudioPreviewCss(css)

  assert.match(scoped, /@keyframes rise\s*\{\s*from\s*\{\s*opacity: 0;/)
  assert.match(scoped, /@font-face\s*\{\s*font-family: Lab;/)
  assert.match(scoped, /@page\s*\{\s*margin: 10mm;/)
  assert.doesNotMatch(scoped, /@keyframes rise\s*\{\s*\.studio-preview-document/)
})

test('preserves quoted braces and data urls inside declarations', () => {
  const scoped = scopeReportStudioPreviewCss(`
.watermark::before {
  content: "{document_code}";
  background-image: url("data:image/svg+xml,<svg>{mark}</svg>");
}
`)

  assert.match(scoped, /\.studio-preview-document \.watermark::before/)
  assert.match(scoped, /content: "\{document_code\}";/)
  assert.match(scoped, /data:image\/svg\+xml,<svg>\{mark\}<\/svg>/)
})

test('studio preview snippets use the production document table system', () => {
  const serialized = JSON.stringify(previewReplacementsByType)

  assert.doesNotMatch(serialized, /#cbd5e1/)
  assert.doesNotMatch(serialized, /Cliente Exemplo|Exportadora Exemplo|Importadora Exemplo/)
  assert.match(previewReplacementsByType.analysis['{sample_details}'], /document-summary-table/)
  assert.match(previewReplacementsByType.analysis['{results_table}'], /class="report-table studio-avoid-break"/)
  assert.match(previewReplacementsByType.proposal['{summary_table}'], /document-financial-summary/)
  assert.equal(previewReplacementsByType.proposal['{bank_account_number}'], '0011223344')
  assert.equal(previewReplacementsByType.proposal['{bank_swift}'], 'BFAAAOLU')
  assert.equal(previewReplacementsByType.invoice['{bank_iban}'], 'AO06 0000 0000 0000 0000 0000 0')
  assert.equal(previewReplacementsByType.receipt['{bank_details}'], 'Pagamento por transferência bancária com referência do documento.')
  assert.match(previewReplacementsByType.invoice['{items_table}'], /class="report-table studio-avoid-break"/)
})

test('studio preview table controls preserve summary-card tables', () => {
  const css = buildReportStudioPreviewCss('.pdf-document .custom-note{color:#143d37;}')

  assert.match(css, /\.studio-preview-document table:not\(\.document-summary-table\)\{border-collapse:collapse !important;\}/)
  assert.match(css, /\.studio-preview-document\{background-color:var\(--studio-page-background-color\);font-family:var\(--studio-document-font\);\}/)
  assert.match(css, /\.studio-preview-document \.document-summary-table\{border-collapse:collapse !important;\}/)
  // Layout tables of the controlled document (letterhead, key-value grids) keep their own rules.
  assert.match(css, /\.studio-preview-document table:not\(\.document-summary-table\):not\(\.doc-plain\) td\{border:0 !important;border-bottom:1px solid var\(--studio-table-border-color\) !important;/)
  assert.match(css, /\.studio-preview-document \.document-summary-cell\{background:var\(--studio-table-summary-bg\) !important;border:1px solid var\(--studio-table-border-color\) !important;/)
  assert.match(css, /\.studio-preview-document \.document-summary-cell \.value\{display:block;color:var\(--studio-table-summary-text-color\) !important;/)
  assert.match(css, /\.studio-preview-document \.document-financial-summary td\{color:var\(--studio-table-summary-text-color\);\}/)
  assert.match(css, /\.studio-preview-document \.custom-note\{color:#143d37;\}/)
})

test('the studio preview draws with the shared controlled-document styles, before the template styles', () => {
  const css = buildReportStudioPreviewCss('.doc-section-title{color:#123456;}', '.doc-section-title{font-weight:bold;}\n.pdf-document h1{font-size:15pt;}')

  assert.match(css, /\.studio-preview-document \.doc-section-title\{font-weight:bold;\}/)
  assert.match(css, /\.studio-preview-document h1\{font-size:15pt;\}/)
  assert.ok(css.indexOf('font-weight:bold') < css.indexOf('color:#123456'))
  assert.doesNotMatch(buildReportStudioPreviewCss('.a{color:red;}'), /undefined/)
})

test('studio chart preview palette keeps dark chart backgrounds readable', () => {
  assert.equal(normalizedHexColor('#143d37'), '#143d37')
  assert.equal(normalizedHexColor('navy', '#f8f4ea'), '#f8f4ea')

  assert.deepEqual(chartSvgPalette('#07110f'), {
    ink: '#fffdf7',
    muted: '#d7e3dc',
    grid: '#48615a',
    markerStroke: '#07110f',
  })

  assert.deepEqual(chartSvgPalette('#f8f4ea'), {
    ink: '#0f172a',
    muted: '#64748b',
    grid: '#cbd5e1',
    markerStroke: '#fffaf0',
  })
})

test('studio chart list parsing preserves decimal-comma values', () => {
  assert.deepEqual(splitStudioChartList('18, 12, 9'), ['18', '12', '9'])
  assert.deepEqual(splitStudioChartList("1,5; 2,75\n3,25"), ['1,5', '2,75', '3,25'])
  assert.deepEqual(splitStudioChartList('#143d37, #d9b05f; #0f766e'), ['#143d37', '#d9b05f', '#0f766e'])
  assert.deepEqual(splitStudioChartList('Recepção, Validação, Emissão'), ['Recepção', 'Validação', 'Emissão'])
  assert.deepEqual(normalizeStudioChartList(['Recepção; Validação', 'Emissão\nAprovação']), ['Recepção', 'Validação', 'Emissão', 'Aprovação'])
  assert.deepEqual(normalizeStudioChartList(['1,5; 2,75', 3]), ['1,5', '2,75', '3'])
})

test('preview charts preserve zero, sign, label position and small decimal values just as the PDF does', () => {
  assert.deepEqual(normalizeStudioChartList([0, 12.5, '0']), ['0', '12.5', '0'])
  const interpolate = value => interpolateStudioPreviewHtml(value)
  const bar = generatedStudioChartSvg({ chart_values: [-2, 0, 2], chart_labels: ['A', 'Zero', 'C'] }, { interpolate })
  assert.match(bar, /<rect [^>]*y="136.0" [^>]*height="66.0"/)
  assert.match(bar, /<rect [^>]*height="0.0".*?>0<\/text>.*?>Zero<\/text>/s)
  assert.match(bar, /<rect [^>]*y="70.0" [^>]*height="66.0"/)
  const line = generatedStudioChartSvg({ chart_type: 'line', chart_values: '-2; 0\n2' })
  assert.match(line, /points="58.0,202.0 293.0,136.0 528.0,70.0"/)
  assert.equal(generatedStudioChartSvg({ chart_values: [2, null, 7], chart_labels: ['A', 'B', 'C'] }), '')
  const empty = generatedStudioChartSvg({ chart_type: 'doughnut', chart_values: '0; 0' })
  assert.match(empty, />0<\/text>/)
  assert.doesNotMatch(empty, /stroke-dasharray|NaN|Infinity/)
  const ring = generatedStudioChartSvg({ chart_type: 'doughnut', chart_values: Array.from({ length: 12 }, (_, i) => i + 1), chart_labels: ['Um'] })
  assert.match(ring, />S12<\/text>/)
  assert.match(ring, /viewBox="0 0 560 (3[7-9]\d|[4-9]\d\d)"/)
  assert.match(generatedStudioChartSvg({ chart_values: '0,0123; 0; 1,25' }), />0.0123<\/text>/)
})

test('studio generated charts interpolate preset placeholders before preview rendering', () => {
  const replacements = {
    '{analysis_chart_title}': 'Estado dos resultados analíticos',
    '{analysis_chart_labels}': 'Recepção, Verificação, Contra-análise',
    '{analysis_chart_values}': '1,5; 2,75\n3,25',
    '{analysis_chart_colors}': '#143d37, #d9b05f, #0f766e',
    '{analysis_chart_background}': '#07110f',
  }
  const interpolate = (value) => interpolateStudioPreviewHtml(value, replacements)
  const svg = generatedStudioChartSvg({
    chart_type: 'line',
    chart_title: '{analysis_chart_title}',
    chart_labels: '{analysis_chart_labels}',
    chart_values: '{analysis_chart_values}',
    chart_colors: '{analysis_chart_colors}',
    chart_background_color: '{analysis_chart_background}',
    chart_primary_color: '#d9b05f',
  }, { interpolate })

  assert.match(svg, /data-chart-type="line"/)
  assert.match(svg, /Estado dos resultados analíticos/)
  assert.match(svg, /Recepção/)
  assert.match(svg, /Contra-análise/)
  assert.match(svg, /#07110f/)
  assert.match(svg, /#fffdf7/)
  assert.match(svg, />1\.5</)
  assert.match(svg, />2\.75</)
  assert.doesNotMatch(svg, /analysis_chart_values|analysis_chart_labels/)
})

test('studio generated charts fall back safely for empty data and invalid colors', () => {
  assert.equal(generatedStudioChartSvg({ chart_values: '{missing_values}' }, { interpolate: () => '' }), '')

  const svg = generatedStudioChartSvg({
    chart_type: 'doughnut',
    chart_title: '<Resumo & risco>',
    chart_labels: ['Amostras', 'Ensaios'],
    chart_values: [3, 5],
    chart_colors: ['gold', '#0f766e'],
    chart_primary_color: 'navy',
    chart_background_color: 'transparent',
    chart_show_values: false,
  })

  assert.match(svg, /data-chart-type="doughnut"/)
  assert.match(svg, /&lt;Resumo &amp; risco&gt;/)
  assert.match(svg, /#0f766e/)
  assert.match(svg, /#f8f4ea/)
  assert.match(svg, /total/)
  assert.doesNotMatch(svg, /gold|navy|transparent/)
})

test('studio preview theme color replacements resolve brand and app placeholders', () => {
  const replacements = studioThemeColorReplacements({
    app_primary_color: '#245f4a',
    app_secondary_color: '#fff4d6',
    app_accent_color: 'invalid',
  })

  assert.deepEqual(replacements, {
    '{brand_primary_color}': '#245f4a',
    '{brand_secondary_color}': '#fff4d6',
    '{brand_accent_color}': '#d9b05f',
    '{app_primary_color}': '#245f4a',
    '{app_secondary_color}': '#fff4d6',
    '{app_accent_color}': '#d9b05f',
  })
  assert.equal(normaliseStudioPreviewHexColor('#123abc', '#000000'), '#123abc')
  assert.equal(normaliseStudioPreviewHexColor('rgb(1 2 3)', '#000000'), '#000000')
  assert.equal(
    interpolateStudioPreviewHtml('<strong style="color:{brand_primary_color}; background:{{ app_secondary_color }};">Marca</strong>', replacements),
    '<strong style="color:#245f4a; background:#fff4d6;">Marca</strong>',
  )
})

test('studio chart svg sanitizer preserves chart markup and strips executable svg content', () => {
  const sanitized = sanitizeStudioChartSvg('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)" viewBox="0 0 120 60"><script>alert(1)</script><foreignObject><body>unsafe</body></foreignObject><a href="javascript:alert(1)"><text onclick="alert(2)">Clique</text></a><rect width="120" height="60" fill="#143d37" style="background-image:url(javascript:alert(3))"/></svg>')

  assert.match(sanitized, /^<svg xmlns="http:\/\/www\.w3\.org\/2000\/svg"/)
  assert.match(sanitized, /<rect width="120" height="60" fill="#143d37"/)
  assert.doesNotMatch(sanitized, /<script|foreignObject|onload=|onclick=|javascript:/i)
  assert.equal(sanitizeStudioChartSvg('<div>not svg</div>'), '')
  assert.equal(sanitizeStudioChartSvg('<svg><rect /></svg><script>alert(1)</script>'), '<svg><rect /></svg>')
  assert.equal(sanitizeStudioChartSvg('<svg><rect /></svg><p>fora do svg</p>'), '<svg><rect /></svg>')
})

test('studio generated qr codes interpolate content and keep print-safe defaults', () => {
  const replacements = {
    '{verification_url}': 'https://lims-unleashed.test/verify/PROP-2026-001',
    '{qr_foreground}': '#143d37',
  }
  const dataUri = generatedStudioQrCodeDataUri({
    qr_content: '{verification_url}',
    qr_foreground_color: '{qr_foreground}',
    qr_background_color: 'transparent',
    qr_error_correction: 'high',
    qr_margin: 99,
  }, {
    interpolate: (value) => interpolateStudioPreviewHtml(value, replacements),
  })
  const svg = decodeURIComponent(dataUri.split(',')[1])

  assert.match(dataUri, /^data:image\/svg\+xml;charset=UTF-8,/)
  assert.match(svg, /^<svg xmlns="http:\/\/www\.w3\.org\/2000\/svg"/)
  assert.match(svg, /shape-rendering="crispEdges"/)
  assert.match(svg, /fill="#143d37"/)
  assert.match(svg, /fill="#ffffff"/)
  assert.equal(studioQrCodeErrorCorrectionLevel('quartile'), 'Q')
  assert.equal(studioQrCodeErrorCorrectionLevel('unknown'), 'L')
  assert.equal(studioQrCodeMargin(99), 32)
  assert.equal(studioQrCodeMargin(-8), 0)
  assert.equal(studioQrCodeMargin('invalid'), 8)
  assert.equal(generatedStudioQrCodeDataUri({ qr_content: '{empty}' }, { interpolate: () => '' }), '')
})

test('studio qr previews are shared and proposal labels are escaped', () => {
  for (const editor of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.match(editor, /studioBlockContent\(block, interpolatePreviewHtml, canvas.report\)/)
    assert.doesNotMatch(editor, /function canvasBlockContentHtml/)
  }
  const interpolate = value => interpolateStudioPreviewHtml(value, { document_code: 'QA', proposal_number: 'PR', caption: '<nome>' })
  for (const report of [true, false]) {
    const html = studioBlockContent({ block_kind: 'qr_code', qr_label: '{caption}' }, interpolate, report)
    assert.match(html, /<img src="data:image\//)
    assert.match(html, /&lt;nome&gt;/)
    assert.ok(html.includes('max-width:' + (report ? 148 : 112) + 'px'))
    const signature = studioBlockContent({ block_kind: 'signature', signature_name: '{caption}' }, interpolate, report)
    assert.match(signature, /&lt;nome&gt;/)
  }
  assert.doesNotMatch(proposalStudioWorkbenchSource, /function qrCodePreviewDataUri/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /function qrCodePreviewDataUri/)
  assert.doesNotMatch(proposalStudioWorkbenchSource, /createQrCode/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /createQrCode/)
})

test('proposal template studio uses shared chart and media preview hardening', () => {
  const html = studioBlockContent.toString()
  assert.match(html, /generatedStudioChartSvg/)
  assert.match(html, /sanitizeStudioChartSvg/)
  assert.match(html, /safePreviewMediaUrl/)
  assert.match(proposalStudioWorkbenchSource, /safePreviewCssUrl/)
  assert.match(html, /const sanitizedChartSvg = sanitizeStudioChartSvg/)
  assert.match(html, /interpolate: interpolatePreviewHtml/)
  const chart = { block_kind: 'chart_snapshot', chart_title: 'Desvio', chart_type: 'doughnut', chart_values: [-2, 0, 2] }
  const graphic = studioBlockContent(chart, String, false)
  assert.match(graphic, /data-chart-type="bar"/)
  assert.match(graphic, /Escala em barras/)
  assert.equal(graphic.match(/>Desvio</g).length, 1)
  assert.doesNotMatch(studioBlockContent({ ...chart, chart_image_url: '/images/test.png' }, String, true), /data-chart-type/)
  assert.doesNotMatch(proposalStudioWorkbenchSource, /function generatedChartSvg/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /function generatedChartSvg/)
  assert.doesNotMatch(proposalStudioWorkbenchSource, /\.split\(\s*\/\\\[\\n,\;\]\+\//)
  assert.doesNotMatch(html, /\$\{interpolatePreviewHtml\(block\.chart_svg\)\}/)
})

test('studio preview media helpers reject executable urls and escape attributes', () => {
  assert.equal(safePreviewMediaUrl('/storage/report-studio/logo.svg'), '/storage/report-studio/logo.svg')
  assert.equal(safePreviewMediaUrl('https://lims-unleashed.test/storage/media/stamp.png'), 'https://lims-unleashed.test/storage/media/stamp.png')
  assert.equal(safePreviewMediaUrl('data:image/png;base64,aGVsbG8='), 'data:image/png;base64,aGVsbG8=')
  assert.equal(safePreviewMediaUrl('javascript:alert(1)'), '')
  assert.equal(safePreviewMediaUrl('data:text/html;base64,PHNjcmlwdD4='), '')
  assert.equal(safePreviewMediaUrl('/storage/media/logo.png\nonerror=alert(1)'), '')
  assert.equal(escapePreviewHtmlAttribute('Selo "Aprovado" <svg>'), 'Selo &quot;Aprovado&quot; &lt;svg&gt;')
  assert.equal(escapePreviewHtmlText('Legenda <strong>não HTML</strong> & segura'), 'Legenda &lt;strong&gt;não HTML&lt;/strong&gt; &amp; segura')
  assert.equal(safePreviewCssUrl('/storage/media/bg "assinada".png'), 'url("/storage/media/bg \\"assinada\\".png")')
  assert.equal(safePreviewCssUrl('vbscript:msgbox(1)'), '')
})

test('studio upload targets resolve to stable media asset roles', () => {
  assert.equal(uploadedStudioAssetKind({ scope: 'document-background' }), 'uploaded_background')
  assert.equal(uploadedStudioAssetKind({ field: 'background_image' }), 'uploaded_background')
  assert.equal(uploadedStudioAssetKind({ scope: 'new-canvas-block', blockKind: 'signature' }), 'uploaded_signature')
  assert.equal(uploadedStudioAssetKind({ scope: 'new-canvas-block', blockKind: 'stamp' }), 'uploaded_stamp')
  assert.equal(uploadedStudioAssetKind({ scope: 'new-canvas-block', blockKind: 'chart_snapshot' }), 'uploaded_chart')
  assert.equal(uploadedStudioAssetKind({ scope: 'new-canvas-block', blockKind: 'image' }), 'uploaded_image')
  assert.equal(uploadedStudioAssetKind({ field: 'signature_image' }), 'uploaded_signature')
  assert.equal(uploadedStudioAssetKind({ field: 'chart_image_url' }), 'uploaded_chart')
  assert.equal(uploadedStudioAssetKind({ scope: 'asset-url' }), 'uploaded_asset')
  assert.equal(uploadedStudioAssetKind({ scope: 'selected-block', field: 'image_url' }), 'uploaded_image')
  assert.equal(uploadedStudioAssetKind(), 'uploaded_image')
})

const picker = readFileSync(new URL('../../resources/js/Components/report-studio/StudioMediaPicker.vue', import.meta.url), 'utf8')
const blockLibrary = readFileSync(new URL('../../resources/js/Components/report-studio/StudioBlockLibrary.vue', import.meta.url), 'utf8')
const studioMedia = readFileSync(new URL('../../resources/js/Composables/useStudioMedia.js', import.meta.url), 'utf8')

test('both editors share a keyboard accessible dialog, upload limits and advanced manual urls', () => {
  for (const source of [proposalStudioWorkbenchSource, reportStudioWorkbenchSource]) {
    assert.match(source, /<StudioMediaPicker v-if="media.target" :media="media" :label="mediaPickerTargetLabel"/)
    assert.match(source, /const mediaPickerTargetLabel = computed\(\(\) =>/)
    assert.match(source, /<StudioBlockLibrary v-model="mediaAssetUrl" :canvas="canvas" :media="media"/)
    assert.match(source, /const assetUrl = mediaAssetDocumentUrl\(asset\)/)
    assert.match(source, /:snippets="snippetLibrary"/)
    assert.match(blockLibrary, /media\.choose\(asset, item => insert\('saved', item\)\)/)
    assert.doesNotMatch(source, /:value="(?:asset\.url|mediaAssetDocumentUrl\(asset\))"|studio-gallery-select|mediaPickerUpload/)
  }
  assert.match(picker, /<Modal show max-width="6xl" :closeable="!media.busy" @close="media.close"/)
  assert.match(picker, /<DialogTitle/)
  const modal = readFileSync(new URL('../../resources/js/Components/modal.vue', import.meta.url), 'utf8')
  assert.match(modal, /onUnmounted\(restoreFocus\)/)
  assert.match(modal, /target\?\.isConnected && document.activeElement === document.body/)
  assert.match(modal, /target.focus\(\{ preventScroll: true \}\)/)
  assert.match(picker, /<details .*?>[\s\S]*?copy\('manual_advanced'\)/)
  assert.match(picker, /safePreviewMediaUrl\(manualUrl.value\)/)
  assert.match(picker, /<StudioImageUpload v-if="media.limits" :limits="media.limits"/)
  assert.match(picker, /role="alert"/)
  assert.match(picker, /copy\('target_label'/)
  assert.doesNotMatch(picker, /Galeria documental|Ligação manual avançada|bg-primary|text-primary|border-primary|ring-primary/)
  for (const editor of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.match(editor, /disabled: Boolean\(media.target \|\| media.busy \|\|/)
    assert.doesNotMatch(editor, /window.addEventListener\('keydown'|startInteraction|alignmentGuides/)
  }
})

test('report studio inspector uses premium product controls for canvas editing', () => {
  const options = studioBlockOptions()
  assert.deepEqual(options.textAlignmentOptions.map(option => option.value), ['left', 'center', 'right', 'justify'])
  assert.deepEqual(options.signatureLineStyleOptions.map(option => option.value), ['solid', 'dashed'])
  assert.deepEqual(options.qrErrorCorrectionOptions.map(option => option.value), ['low', 'medium', 'quartile', 'high'])
  assert.match(reportStudioWorkbenchSource, /class="studio-inspector-select/)
  for (const source of [proposalStudioWorkbenchSource, reportStudioWorkbenchSource]) {
    assert.match(source, /<StudioBlockEditor :canvas="canvas" :options="blockOptions" :media="media" :errors=/)
    assert.doesNotMatch(source, /Blocos posicionáveis|const canvasLayoutPresets = \[/)
  }
  for (const field of ['signature_image', 'image_url', 'chart_image_url', 'background_image']) {
    assert.ok(blockEditor.includes(`media.open('selected-block', '${field}')`))
  }
  assert.match(blockEditor, /v-model="selectedCanvasBlock.background_image_fit"/)
  assert.match(reportStudioWorkbenchSource, /class="studio-media-picker-button/)
  assert.match(blockEditor, /Para sobrepor o carimbo à assinatura/)
  assert.match(reportStudioWorkbenchSource, /\.studio-inspector-select/)
  assert.match(reportStudioWorkbenchSource, /\.studio-media-picker-button--secondary/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /<select v-model="selectedCanvasBlock[^>]*focus:border-primary-500/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /<select v-model="props\.layoutSchema\.document_font_family"[^>]*focus:border-primary-500/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /<select v-model="snippetTarget"[^>]*focus:border-primary-500/)
})

test('both studios search the image metadata and preserve the printable image for all targets', () => {
  assert.match(picker, /const search = ref\(''\)/)
  assert.match(picker, /const kind = ref\('all'\)/)
  assert.match(picker, /asset.label, asset.source, asset.author, asset.mime_type, asset.url/)
  assert.match(picker, /v-for="\(count, value\) in kinds"/)
  assert.match(picker, /v-for="asset in filtered"/)
  assert.match(picker, /copy\('search_placeholder'\)/)
  assert.match(picker, /media.choose\(asset\)/)
  assert.match(picker, /:aria-pressed="value === kind"/)
  assert.doesNotMatch(picker, /v-for="asset in media.library"|asset.pdf_url/)
  assert.equal(mediaAssetDocumentUrl({ pdf_url: 'embedded', url: 'thumbnail' }), 'embedded')
  assert.equal(mediaAssetDocumentUrl({ url: 'manual' }), 'manual')
  assert.equal(mediaAssetDocumentUrl(null), '')
})

test('the gallery resolves only the requested asset, rejects unavailable images and cancels on disposal', async () => {
  const makeLibrary = new Function('Vue', 'usePage', 'useHttp', 'uploadedStudioAssetKind', 'route',
    `const { computed, onScopeDispose, reactive, ref, watch } = Vue; ${studioMedia.slice(studioMedia.indexOf('export function')).replace('export ', '')};return useStudioMedia`)
  let reads = 0
  let cancelled = 0
  let completed
  const gallery = [{ id: 'first', kind: 'uploaded_stamp', studio_url: '/first' }]
  const result = { ...gallery[0], pdf_url: 'data:image/png;base64,YQ==' }
  const applied = []
  const sent = []
  const scope = Vue.effectScope()
  const limits = Vue.ref(null)
  const useHttp = fields => Vue.reactive({
    ...fields, errors: {}, processing: false,
    cancel() { cancelled++ },
    async get(url) {
      assert.equal(url, '/first')
      this.processing = true
      reads++
      const data = await new Promise(resolve => { completed = resolve })
      this.processing = false
      return data
    },
    async post(url) {
      sent.push([url, this.file, this.studio_asset_kind, this.studio_asset_context])
      return { asset: { ...result, id: 'second', kind: this.studio_asset_kind } }
    },
    clearErrors() {},
    defaults() { return this },
    reset() { this.file = null },
  })
  const useMedia = makeLibrary(Vue, () => Vue.reactive({ props: { studioUpload: limits } }), useHttp, uploadedStudioAssetKind, name => name)
  const media = scope.run(() => useMedia(() => gallery, 'report_studio', (image, target) => applied.push([image.id, target.scope])))
  assert.equal(reads, 0)
  await media.send(['one'])
  assert.equal(sent.length, 0)
  media.open('document-background')
  const pending = media.choose(gallery[0])
  media.open('asset-url')
  await media.choose(gallery[0])
  media.close()
  assert.equal(reads, 1)
  assert.equal(media.target.scope, 'document-background')
  completed({ asset: { ...result, id: 'unrelated' } })
  await pending
  assert.ok(media.error)
  assert.equal(applied.length, 0)
  const loading = media.choose(gallery[0])
  completed({ asset: result })
  await loading
  assert.equal(media.target, null)
  assert.equal(media.error, '')
  limits.value = { maxKilobytes: 5120 }
  media.open('selected-block', 'signature_image')
  await media.send(['one', 'two'])
  assert.ok(media.error)
  assert.equal(sent.length, 0)
  await media.send(['one'])
  assert.deepEqual(sent, [['media.store', 'one', 'uploaded_signature', 'report_studio']])
  assert.equal(media.signatures[0].id, 'second')
  assert.equal(gallery.length, 1)
  assert.deepEqual(applied, [['first', 'document-background'], ['second', 'selected-block']])
  media.open('asset-url')
  const late = media.choose(gallery[0])
  scope.stop()
  completed({ asset: result })
  await late
  assert.equal(applied.length, 2)
  assert.equal(cancelled, 2)
})

test('document studios expose page background color as a first-class surface control', () => {
  assert.match(reportStudioWorkbenchSource, /page_background_color/)
  assert.match(reportStudioWorkbenchSource, /--studio-page-background-color/)
  assert.match(reportStudioWorkbenchSource, /Cor de página/)
  assert.match(reportStudioWorkbenchSource, /colorInputValue\(props\.layoutSchema\.page_background_color, '#fffdf7'\)/)
  assert.match(proposalStudioWorkbenchSource, /page_background_color/)
  assert.match(proposalStudioWorkbenchSource, /Cor da página/)
  assert.match(proposalStudioWorkbenchSource, /backgroundColor: safeCssColorValue\(form\.layout_schema\.page_background_color, '#fffdf7'\)/)
})

test('report studio exposes conditional snippets for optional PDF sections', () => {
  assert.match(reportStudioWorkbenchSource, /const conditionalSnippetLibrary = \[/)
  assert.match(reportStudioWorkbenchSource, /\{if:observations\}/)
  assert.match(reportStudioWorkbenchSource, /\{endif:observations\}/)
  assert.match(reportStudioWorkbenchSource, /\{\{ifnot:observations\}\}/)
  assert.match(reportStudioWorkbenchSource, /\{\{endif:observations\}\}/)
  assert.match(reportStudioWorkbenchSource, /\.\.\.conditionalSnippetLibrary/)
})

test('studio preview interpolation mirrors generated PDF conditional semantics', () => {
  const html = [
    '{if:observations}<p>{observations}</p>{endif:observations}',
    '{if:missing}<p class="hidden">Hidden</p>{endif:missing}',
    '{ifnot:missing}<span>{{proposal_number}}</span>{endif:missing}',
    '{{ifnot:false_value}}<em>{{footer_label}}</em>{{endif:false_value}}',
    '<strong>{{braced_value}}</strong>',
  ].join('')

  const output = interpolateStudioPreviewHtml(html, {
    '{observations}': 'Validação comercial aceite.',
    proposal_number: 'PROP-2026-009',
    false_value: '0',
    footer_label: 'Página 1/2',
    '{{braced_value}}': 'Valor normalizado',
  })

  assert.match(output, /Validação comercial aceite\./)
  assert.match(output, /PROP-2026-009/)
  assert.match(output, /Página 1\/2/)
  assert.match(output, /Valor normalizado/)
  assert.doesNotMatch(output, /class="hidden"|if:observations|ifnot:false_value/)
  assert.equal(normaliseStudioPreviewPlaceholderToken('{{ proposal_number }}'), 'proposal_number')
  assert.deepEqual(normalizeStudioPreviewReplacements({ '{proposal_number}': 'P-1', proposal_status: null }), {
    proposal_number: 'P-1',
    proposal_status: '',
  })
  assert.equal(isStudioConditionalPlaceholderKey('if:observations'), true)
  assert.equal(studioPreviewValueIsTruthy('<strong>não</strong>'), false)
  assert.equal(studioPreviewValueIsTruthy('Aprovado'), true)
})

test('document studios share preview interpolation instead of duplicating conditional parsers', () => {
  assert.match(reportStudioWorkbenchSource, /interpolateStudioPreviewHtml/)
  assert.match(reportStudioWorkbenchSource, /studioPlaceholderTokenPattern/)
  assert.match(reportStudioWorkbenchSource, /isStudioConditionalPlaceholderKey/)
  assert.match(reportStudioWorkbenchSource, /studioThemeColorReplacements\(page\.props\?\.settings \|\| \{\}\)/)
  assert.match(proposalStudioWorkbenchSource, /interpolateStudioPreviewHtml/)
  assert.match(proposalStudioWorkbenchSource, /studioThemeColorReplacements\(page\.props\?\.settings \|\| \{\}\)/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /function resolvePreviewConditionalBlocks/)
  assert.doesNotMatch(proposalStudioWorkbenchSource, /function resolvePreviewConditionalBlocks/)
  assert.match(proposalStudioWorkbenchSource, /previewFooterHtmlForPage\(pageNumber, totalPages\)[\s\S]*PAGENO: String\(pageNumber\)[\s\S]*nbpg: String\(totalPages\)/)
})

test('document studios normalize canvas block placement before PDF preview and save', () => {
  assert.match(reportStudioWorkbenchSource, /page: \(\) => currentPreviewSegment\.value/)
  assert.match(proposalStudioWorkbenchSource, /page: \(\) => currentPreviewSegment\.value/)
  for (const source of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.match(source, /useStudioBlocks\(\{/)
    assert.doesNotMatch(source, /function (normalizeCanvasBlockPlacement|duplicateCanvasBlock|removeCanvasBlock|addCanvasBlock)\(/)
  }
  assert.match(reportStudioWorkbenchSource, /normalizeCanvasBlockPlacements\(\)[\s\S]*props\.layoutSchema\.variable_catalog = translatedPlaceholders\.value/)
  assert.match(proposalStudioWorkbenchSource, /function documentPayload\(\) \{\s+normalizeCanvasBlockPlacements\(\)[\s\S]*variable_catalog: translatedPlaceholders\.value/)
  assert.match(proposalStudioWorkbenchSource, /body: JSON\.stringify\(documentPayload\(\)\)/)
  assert.match(proposalStudioWorkbenchSource, /form\.transform\(documentPayload\)/)
})

test('studio image focal helpers normalize keywords and percentage coordinates', () => {
  assert.deepEqual(imagePositionCoordinates('center center'), { x: 50, y: 50 })
  assert.deepEqual(imagePositionCoordinates('top left'), { x: 0, y: 0 })
  assert.deepEqual(imagePositionCoordinates('right bottom'), { x: 100, y: 100 })
  assert.deepEqual(imagePositionCoordinates('37% 68%'), { x: 37, y: 68 })
  assert.deepEqual(imagePositionCoordinates('135% -4%'), { x: 50, y: 50 })
  assert.equal(imagePositionStringFromCoordinates(37.4, 68.6), '37% 69%')
  assert.equal(imagePositionStringFromCoordinates(135, -4), '100% 0%')
})

test('report and proposal preview geometry mirrors custom PDF page settings', () => {
  const exportSettings = {
    paper_size: 'custom',
    custom_page_width: 250,
    custom_page_height: 180,
    orientation: 'L',
    margin_top: 18,
    margin_right: 12,
    margin_bottom: 16,
    margin_left: 10,
    first_page_margin_top: 48,
  }

  assert.deepEqual(studioPageDimensions(exportSettings), {
    width: 250,
    height: 180,
  })
  assert.equal(studioPageFormatLabel(exportSettings), '250 × 180 mm · Paisagem')
  assert.deepEqual(studioPageMargins(exportSettings, 1), {
    top: '26.666666666666668%',
    right: '4.8%',
    bottom: '8.88888888888889%',
    left: '4%',
  })
  assert.deepEqual(studioPageMargins(exportSettings, 2), {
    top: '10%',
    right: '4.8%',
    bottom: '8.88888888888889%',
    left: '4%',
  })
})

test('a new studio model starts from the system document of its type', () => {
  const page = readFileSync(new URL('../../resources/js/Pages/ReportStudios/Index.vue', import.meta.url), 'utf8')

  // New, reset and edited models all take the server's document for the type as their base.
  assert.match(page, /const systemPresetFor = \(studioType\) => props\.systemPresets\.find\(\(preset\) => preset\.category === studioType\)/)
  assert.match(page, /layout_schema: startingLayoutFor\('analysis'\),\s*export_settings: startingExportSettingsFor\('analysis'\)/)
  assert.match(page, /form\.layout_schema = startingLayoutFor\('analysis'\)\s*form\.export_settings = startingExportSettingsFor\('analysis'\)/)
  assert.match(page, /\.\.\.startingLayoutFor\(template\.studio_type\),\s*\.\.\.plainCopy\(template\.layout_schema\)/)
  assert.match(page, /form\.layout_schema = startingLayoutFor\(studioType\)/)

  // The last-resort layout carries no document of its own for the server to print.
  const fallback = page.slice(page.indexOf('const defaultLayoutSchema = {'), page.indexOf('const studioDocumentTokens = {'))
  for (const surface of ['first_page_header_html', 'default_header_html', 'footer_html', 'body_html', 'styles_css']) {
    assert.match(fallback, new RegExp(`${surface}: '',`), surface)
  }
  assert.doesNotMatch(fallback, /#143d37|#fffdf7|report_title/)
})

test('the studio canvas shows the values the server prints the preview with', () => {
  const page = readFileSync(new URL('../../resources/js/Pages/ReportStudios/Index.vue', import.meta.url), 'utf8')
  const replacements = page.slice(page.indexOf('const previewReplacements = computed('), page.indexOf('const previewPdfHref'))

  // Server values come last, so they win over the local samples.
  assert.ok(replacements.indexOf('previewReplacementsByType[form.studio_type]') < replacements.indexOf('props.canvasSampleValues?.shared'))
  assert.ok(replacements.indexOf('props.canvasSampleValues?.shared') < replacements.indexOf('props.canvasSampleValues?.types?.[form.studio_type]'))

  const merged = normalizeStudioPreviewReplacements({
    ...previewReplacementsByType.analysis,
    '{lab_name}': 'Laboratório do servidor',
    '{customer_block}': '<div class="doc-section">Cliente</div>',
  })
  const html = interpolateStudioPreviewHtml('<b>{{lab_name}}</b>{customer_block}{sample_lot}', merged)
  assert.equal(html, '<b>Laboratório do servidor</b><div class="doc-section">Cliente</div>LT-2026-044')
})

test('application table styling stays out of the studio document canvas', () => {
  const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8')
  const tableRules = css.split('\n').filter((line) => line.includes('table:not(.lab-table, [data-bare]):not(:where('))

  const themedTables = css.split('\n').filter(line => /^\..*:where\((?:table|thead|tbody tr|td\)|th\))/.test(line)
    && (line.startsWith('.dark :where') || line.includes('.lims-backoffice-content :where(')))
  assert.ok(themedTables.length >= 12)
  for (const rule of themedTables) {
    assert.ok(rule.includes(':not(:where(.pdf-document, .studio-preview, .studio-preview-document, .report-preview) *)'), rule)
  }
  assert.equal(tableRules.length, 3)
  for (const rule of tableRules) {
    assert.match(rule, /\.pdf-document, \.studio-preview, \.studio-preview-document, \.report-preview\) \*\)/)
  }
})

test('the studio shows the document body with document styles only', () => {
  const paper = readFileSync(new URL('../../resources/js/Components/report-studio/StudioPaper.vue', import.meta.url), 'utf8')
  assert.doesNotMatch(paper, /class="prose[^"]*" v-html="page\.content"/)
  assert.match(paper, /class="studio-preview-body" .*v-html="page\.content"/)
  for (const workbench of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.match(workbench, /<StudioPaper /)
    assert.match(workbench, /buildReportStudioPreviewCss\(/)
    assert.match(workbench, /<component :is="'style'" v-text="previewScopedCss"/)
  }

  const css = buildReportStudioPreviewCss('ul{margin:0;}', '.doc-kv td{font-size:8.2pt;}')
  const defaults = css.indexOf(':where(.studio-preview-body) :where(ul){list-style:disc;')
  const base = css.indexOf('.studio-preview-document .doc-kv td')
  const own = css.lastIndexOf('.studio-preview-document ul')

  // Print defaults first, then the shared document styles, then the template's own.
  assert.ok(defaults >= 0 && defaults < base && base < own)
})

test('a studio theme restyles a controlled document without replacing its letterhead', () => {
  const workbench = readFileSync(new URL('../../resources/js/Components/report-studio/studio-workbench.vue', import.meta.url), 'utf8')
  const source = workbench.slice(workbench.indexOf('function isControlledDocumentSurface('), workbench.indexOf('function syncAssetUrlFromBackground('))
  const themeMayReplaceSurface = new Function(`${source.slice(0, source.indexOf('function applyThemePreset('))}; return themeMayReplaceSurface`)()

  const letterhead = '<table class="doc-letterhead doc-plain"><tr><td>{{lab_name}}</td></tr></table>'
  const running = '<table class="doc-running doc-plain"><tr><td>{{document_code}}</td></tr></table>'
  const footer = '<table class="doc-footer doc-plain"><tr><td>Página {PAGENO} de {nbpg}</td></tr></table>'

  // The surfaces that identify, revise and number a controlled document stay.
  assert.equal(themeMayReplaceSurface(letterhead, '{{lab_name}}'), false)
  assert.equal(themeMayReplaceSurface(running, '{{document_code}}'), false)
  assert.equal(themeMayReplaceSurface(footer, '{PAGENO}/{nbpg}'), false)

  // An empty surface, or an earlier theme's own header, is still the theme's to set.
  assert.equal(themeMayReplaceSurface('', '{{lab_name}}'), true)
  assert.equal(themeMayReplaceSurface('<div style="color:#143d37">{{lab_name}}</div>', '{{lab_name}}'), true)
  assert.equal(themeMayReplaceSurface('<div>Cabeçalho próprio</div>', '{{lab_name}}'), false)

  for (const surface of ['first_page_header_html', 'default_header_html', 'footer_html']) {
    assert.match(source, new RegExp(`if \\(themeMayReplaceSurface\\(props\\.layoutSchema\\.${surface}, `), surface)
  }
})

test('QR codes are sized by width alone, so they stay square', () => {
  const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')

  // Studio canvases: the width may give way to the block, the height always follows it.
  for (const report of [true, false]) {
    const path = report ? 'report' : 'proposal'
    const elements = studioBlockContent({ block_kind: 'qr_code', qr_content: 'QA' }, String, report).match(/<img src="data:image\/[^>]*>/g) ?? []

    assert.ok(elements.length > 0, path)
    for (const element of elements) {
      assert.match(element, /width:100%; max-width:\d+px; height:auto; aspect-ratio:1 \/ 1;/, path)
    }
  }

  // The letterhead code on the canvas takes the printed rule: no height of its own to be squeezed against.
  const printed = read('resources/views/PDFs/partials/premium-document-style.blade.php').match(/\.doc-letterhead \.doc-letterhead-qr img \{[^}]*\}/)?.[0] ?? ''
  const scoped = buildReportStudioPreviewCss('', printed)
  const rule = scoped.match(/\.studio-preview-document \.doc-letterhead \.doc-letterhead-qr img\s*\{([^}]*)\}/)?.[1] ?? ''

  assert.match(rule, /width: 21mm;/)
  assert.match(rule, /height: auto;/)
  assert.match(rule, /max-width: none;/)
  assert.match(rule, /aspect-ratio: 1 \/ 1;/)

  // Screens that show a record's code keep it undistorted in a tight row.
  for (const path of ['resources/js/Pages/DirectCollections/Index.vue', 'resources/js/Pages/Proposals/Show.vue']) {
    assert.match(read(path), /<img :src="[^"]*qr"[^>]*class="aspect-square h-16 w-16 shrink-0 object-contain"/, path)
  }
})

test('the canvas breaks a long body between blocks, never through one', () => {
  const rows = (count, height, from = 0) => Array.from({ length: count }, (_value, index) => ({ top: from + index * height, bottom: from + (index + 1) * height }))

  // Ten 40px rows, 150px on the first page and 200px after: breaks fall on row edges.
  assert.deepEqual(paginateFlow(rows(10, 40), 400, 150, 200), [0, 120, 320])

  // A body that fits stays on one page, sub-pixel overshoot included.
  assert.deepEqual(paginateFlow(rows(5, 40), 200, 200, 200), [0])
  assert.deepEqual(paginateFlow([{ top: 0, bottom: 200.4 }], 200.4, 200, 200), [0])

  // A heading is not left alone at the foot of a page: it moves on with what it introduces.
  const withHeading = [...rows(3, 40), { top: 120, bottom: 140, heading: true }, { top: 140, bottom: 220 }]
  assert.deepEqual(paginateFlow(withHeading, 220, 180, 200), [0, 120])

  // Only a block taller than a whole page is cut through, at the page edge.
  assert.deepEqual(paginateFlow([{ top: 0, bottom: 30 }, { top: 30, bottom: 530 }], 530, 200, 200), [0, 30, 230, 430])

  // Bare text has nothing to break between: one page per page height.
  assert.deepEqual(paginateFlow([], 450, 200, 200), [0, 200, 400])

  // No room measured yet (frame not laid out): one page, nothing guessed.
  assert.deepEqual(paginateFlow(rows(10, 40), 400, 0, 0), [0])
})

test('explicit page breaks and flowed pages number as one document', () => {
  const pages = flowPages(['<p>A</p>', '<p>B</p>'], [[0, 120, 320], [0]])

  assert.deepEqual(pages.map((page) => [page.content, page.segmentNumber, page.flowIndex, page.offset, page.limit]), [
    ['<p>A</p>', 1, 0, 0, 120],
    ['<p>A</p>', 1, 1, 120, 200],
    ['<p>A</p>', 1, 2, 320, null],
    ['<p>B</p>', 2, 0, 0, null],
  ])

  // Before anything is measured each segment is one page, as it always was.
  assert.deepEqual(flowPages(['<p>A</p>', '<p>B</p>']).map((page) => page.offset), [0, 0])
  assert.deepEqual(flowPages([]), [])
})

test('blocks that must stay whole are measured as one piece', () => {
  const element = (rect, { matches = [], children = [] } = {}) => ({
    children,
    matches: (selector) => selector.split(',').some((part) => matches.includes(part.trim())),
    getBoundingClientRect: () => rect,
  })
  const root = element({ top: 100, bottom: 400, height: 300 }, {
    children: [
      element({ top: 100, bottom: 120, height: 20 }, { matches: ['.doc-section-title'] }),
      element({ top: 120, bottom: 220, height: 100 }, {
        children: [
          element({ top: 120, bottom: 170, height: 50 }, { matches: ['tr'], children: [element({ top: 120, bottom: 170, height: 50 })] }),
          element({ top: 170, bottom: 220, height: 50 }, { matches: ['tr'] }),
        ],
      }),
      element({ top: 220, bottom: 400, height: 180 }, { matches: ['.doc-keep'], children: [element({ top: 220, bottom: 300, height: 80 }, { matches: ['tr'] })] }),
      element({ top: 400, bottom: 400, height: 0 }),
    ],
  })

  assert.deepEqual(collectFlowBlocks(root), [
    { top: 0, bottom: 20, heading: true },
    { top: 20, bottom: 70, heading: false },
    { top: 70, bottom: 120, heading: false },
    { top: 120, bottom: 300, heading: false },
  ])
  assert.deepEqual(collectFlowBlocks(null), [])
  assert.deepEqual(collectFlowBlocks(root, 0.5), [
    { top: 0, bottom: 40, heading: true },
    { top: 40, bottom: 140, heading: false },
    { top: 140, bottom: 240, heading: false },
    { top: 240, bottom: 600, heading: false },
  ])
})

test('both studios turn measured breaks into the same individual sheets and page controls', () => {
  const segments = ref(['A', 'B'])
  const active = ref(2)
  const mode = ref('paged')
  const pages = useStudioPages(segments, active, mode)
  assert.equal(pages.editorCanvasPage.value.content, 'B')
  pages.recordFlowBreaks('editor', [[0, 120], [0]])
  assert.equal(pages.previewPages.value.length, 3)
  assert.equal(pages.currentPreviewSegment.value, 1)
  assert.deepEqual(pages.visiblePreviewPages.value, [
    { pageNumber: 2, segmentNumber: 1, content: 'A', flowIndex: 1, offset: 120, limit: null },
  ])
  pages.recordFlowBreaks('preview', [[0, 110, 160], [0]])
  assert.equal(pages.editorCanvasPage.value.limit, 50)
  mode.value = 'all'
  assert.deepEqual(pages.visiblePreviewPages.value.map(p => p.pageNumber), [1, 2, 3, 4])
  pages.recordFlowBreaks('preview', null)
  assert.deepEqual(pages.visiblePreviewPages.value.map(p => p.offset), [0, 120, 0])
  active.value = 999
  assert.equal(pages.currentPreviewPage.value, 3)
  assert.equal(pages.currentPreviewSegment.value, 2)
  segments.value = []
  assert.equal(pages.currentPreviewPage.value, 1)
  assert.equal(pages.editorCanvasPage.value.content, '')
})

test('the studio pages the body on both canvases and keeps the footer on the page', () => {
  const workbench = readFileSync(new URL('../../resources/js/Components/report-studio/studio-workbench.vue', import.meta.url), 'utf8')
  const measure = readFileSync(new URL('../../resources/js/Components/report-studio/studio-flow-measure.vue', import.meta.url), 'utf8')

  const paper = readFileSync(new URL('../../resources/js/Components/report-studio/StudioPaper.vue', import.meta.url), 'utf8')
  assert.match(paper, /<StudioFlowMeasure/)
  assert.match(workbench, /@measured="recordFlowBreaks\('editor', \$event\)"/)
  for (const studio of [workbench, proposalStudioWorkbenchSource]) {
    assert.match(studio, /@measured="recordFlowBreaks\('preview', \$event\)"/)
    assert.match(studio, /useStudioPages\(previewSegments, activePreviewPage, previewDisplayMode\)/)
    assert.match(studio, /:segments="index === 0 \? previewSegments : undefined"/)
  }
  assert.match(paper, /class="studio-preview-flow" :style=".*page\.limit/)
  assert.match(paper, /data-canvas-surface="content" class="relative min-h-0 flex-1"/)
  assert.match(paper, /\.studio-preview-flow \{ overflow: hidden; \}/)
  assert.match(paper, /marginTop: -page\.offset/)
  assert.match(paper, /page\.flowIndex === 0/)

  // The skeleton measures with the spacing the canvas surfaces have.
  assert.match(measure, /emit\('measured', null\)/)
  for (const band of ['header', 'footer']) {
    assert.equal(measure.match(new RegExp(`class="print-${band}"`, 'g'))?.length, 2)
    assert.match(paper, new RegExp(`data-canvas-surface="${band}" class="print-${band} relative"`))
    assert.ok(paper.includes(`min-height: var(--${band}-space)`))
  }
  assert.match(paper, /'--header-space': parseFloat\(top\) \* pageHeight\.value \/ 100/)
  assert.match(paper, /'--footer-space': parseFloat\(bottom\) \* pageHeight\.value \/ 100/)
  assert.doesNotMatch(paper, /:style="margin\(page\.pageNumber\)"/)

  assert.match(buildReportStudioPreviewCss('', ''), /\.studio-preview-document \.studio-preview-body\{display:flow-root;\}/)
})

test('reports use a single keyboard-accessible native list for presets, content and files', () => {
  const list = readFileSync(new URL('../../resources/js/Components/report-studio/StudioChoices.vue', import.meta.url), 'utf8')
  assert.equal((reportStudioWorkbenchSource + picker + blockLibrary).match(/<StudioChoices /g).length, 3)
  assert.match(picker, /<StudioChoices .*:count="filtered.length"/)
  assert.match(picker, /:key="kind \+ search"/)
  assert.match(picker, /<li v-for="asset in filtered"/)
  for (const editor of [proposalStudioWorkbenchSource, reportStudioWorkbenchSource]) {
    assert.match(blockLibrary, /<StudioImageSource v-model="mediaAssetUrl"/)
    assert.doesNotMatch(editor, /min-w-\[280px\] snap-start/)
    assert.match(blockEditor, /<StudioImageSource v-model="selectedCanvasBlock.signature_image"/)
    assert.doesNotMatch(editor, /<BaseInput v-model="[^"]*background_image_path"/)
  }
  assert.ok(reportStudioWorkbenchSource.includes(':count="props.presets.length"'))
  assert.ok(blockLibrary.includes(':count="snippets.length"'))
  assert.doesNotMatch(reportStudioWorkbenchSource, /swiper/i)
  assert.match(list, /scroll-snap-type: inline mandatory/)
  assert.equal(list.match(/:aria-controls="id"/g).length, 2)
  assert.match(list, /role="status"/)
  assert.match(list, /@scroll.passive="measure"/)
  assert.match(list, /useResizeObserver\(list, measure\)/)
})

test('the library counts active models and filters on document type independent of PDF renderer', () => {
  const page = readFileSync(new URL('../../resources/js/Pages/ReportStudios/Index.vue', import.meta.url), 'utf8')
  const props = {
    templates: [
      { status: 'draft', studio_type: 'analysis', renderer: 'chrome' },
      { status: 'active', studio_type: 'analysis', renderer: 'internal' },
      { status: 'archived', studio_type: 'invoice', renderer: 'canva' },
    ], summary: {}, studioAssets: [],
  }
  const model = page.slice(page.indexOf('const studioSummaryCards'), page.indexOf('const filteredTemplates'))
  const [summary, types] = new Function('props', 'computed', model + ';return [studioSummaryCards, templateTypeOptions]')(props, fn => fn())
  assert.deepEqual(types, ['analysis', 'invoice'])
  assert.equal(summary.find(card => card.key === 'active_models').value, 1)
  assert.equal(page.match(/v-for="template in filteredTemplates"/g).length, 1)
  assert.match(page, /if \(form.isDirty\) \{\s+pendingDraft.value/)
  assert.match(page, /plainCopy\(template.export_settings\)/)
  assert.match(page, /const archiveForm = useForm\(\{\}\)/)
  assert.match(page, /:aria-pressed="studioWorkspaceView === 'editor'"/)
  assert.doesNotMatch(reportStudioWorkbenchSource.split('<template>')[1], /<h1|:href="props.backHref"/)
  assert.match(reportStudioWorkbenchSource, /if \(studioQualityIssues.value.length\) \{/)
})

test('selecting a model detaches nested reactive data and confirms before replacing a draft', async () => {
  const { reactive } = await import('vue')
  const source = reactive({ category: 'analysis', layout_schema: { canvas_blocks: [{ title: 'Logo' }] }, export_settings: { margin_left: 16 } })
  const body = reportStudioWorkbenchSource.split('function applyBaseModelPreset(source) {')[1].split('const presetCanvasBlocks =')[0]
  const props = { form: { isDirty: true } }
  const pendingPreset = { value: null }
  const apply = new Function('source', 'props', 'pendingPreset', body + 'return {layoutPreset, exportPreset}')
  assert.equal(apply(source, props, pendingPreset), undefined)
  assert.equal(pendingPreset.value, source)
  const { layoutPreset, exportPreset } = apply(pendingPreset.value, props, pendingPreset)
  layoutPreset.canvas_blocks[0].title = 'Outro'
  exportPreset.margin_left = 20
  assert.equal(pendingPreset.value, null)
  assert.equal(source.layout_schema.canvas_blocks[0].title, 'Logo')
  assert.equal(source.export_settings.margin_left, 16)
})

test('template forms preserve identity and detach layouts when confirming a new base', async () => {
  const { reactive } = await import('vue')
  const source = proposalStudioWorkbenchSource
  const initial = reactive({ name: 'Modelo', is_active: false,
    layout_schema: { canvas_blocks: [{ title: 'Cabeçalho' }] }, export_settings: { margin_top: 0 } })
  const props = { template: initial }
  const draft = new Function('props', source.slice(source.indexOf('function draft(source)'), source.indexOf('const form = useForm')) + 'return draft')(props)
  const form = { ...draft(initial), clearErrors() {} }
  form.layout_schema.canvas_blocks[0].title = 'Revisão'
  assert.equal(initial.layout_schema.canvas_blocks[0].title, 'Cabeçalho')
  assert.equal(form.export_settings.margin_top, 0)
  const preset = reactive({ name: 'Base', content: '<p>Corpo</p>', is_active: true, layout_schema: { canvas_blocks: [{ title: 'Novo' }] } })
  const state = { confirmation: {}, props, form, draft, selectedCanvasBlockId: {}, activePreviewPage: {}, mediaAssetUrl: {},
    presetMenu: { value: { open: true } }, section: {}, nextTick() {} }
  const selectPreset = new Function(...Object.keys(state),
    source.slice(source.indexOf('function selectPreset(preset)'), source.indexOf('function confirmChange()')) + 'return selectPreset')(...Object.values(state))
  selectPreset(preset)
  assert.equal(form.layout_schema.canvas_blocks[0].title, 'Revisão')
  state.confirmation.value.apply()
  assert.equal(form.name, initial.name)
  assert.equal(form.is_active, false)
  assert.equal(form.content, preset.content)
  assert.equal(form.layout_schema.canvas_blocks[0].title, 'Novo')
  form.layout_schema.canvas_blocks[0].title = 'Outra revisão'
  assert.equal(preset.layout_schema.canvas_blocks[0].title, 'Novo')
  assert.equal(state.presetMenu.value.open, false)
  assert.equal(state.section.value, 'document')
})

for (const report of [true, false]) {
  const subject = report ? 'report' : 'proposal'
  const surfaces = [{ value: 'content' }, { value: 'footer_html' }]
  const editor = (layout = ref({})) => useStudioBlocks({
    schema: () => layout.value, page: () => 3, surfaces, report, target: ref('content'),
  })

  test(subject + ' copies have a distinct ID and detached values even when duplicating a locked block', () => {
    const { canvas, canvasBlocks, selectedCanvasBlock } = editor()
    const original = canvas.add({
      title: 'É'.repeat(255), is_locked: true, x: 100, y: 100, width: 42, chart_values: [1, 2],
      ...(report && { is_hidden: true }),
    })
    assert.equal(original.qr_content, report ? '{{document_code}}' : '{proposal_number}')
    const copy = canvas.duplicate(original)
    assert.notEqual(original.id, copy.id)
    assert.equal(selectedCanvasBlock.value, copy)
    assert.equal(copy.title.length, 255)
    assert.ok(copy.title.endsWith(' (cópia)'))
    assert.ok(copy.x + copy.width <= 100 && copy.y < 100)
    assert.equal(copy.is_locked, false)
    assert.equal(copy.is_hidden, report ? false : undefined)
    copy.chart_values[0] = 0
    assert.deepEqual(original.chart_values, [1, 2])
    canvas.remove(copy.id)
    assert.equal(selectedCanvasBlock.value, report ? null : original)
    assert.deepEqual(canvasBlocks.value, [original])
    canvas.remove(original.id)
    assert.equal(selectedCanvasBlock.value, null)
  })

  test(subject + ' keeps charts in the text flow unless positioned freely and counts empty pages', () => {
    const { canvas, previewContentBlocksForPage } = editor()
    const legacy = canvas.add({ block_kind: 'chart_snapshot', y: 42 })
    const block = canvas.insert('chart_snapshot')
    assert.equal(canvas.inline, true)
    assert.deepEqual(previewContentBlocksForPage(1), [legacy])
    assert.deepEqual(previewContentBlocksForPage(1, true), [block])
    block.x = 92
    block.page_scope = 'specific'
    block.page_number = 3
    const pages = canvas.pages('A<pagebreak/><pagebreak />Fim', item => inlineStudioBlock(item, {
      canvas, interpolate: text => text, content: () => 'Gráfico',
    }))
    assert.deepEqual(pages.slice(0, 2), ['A', ''])
    assert.match(pages[2], /studio-avoid-break.*margin-left:36%.*Gráfico.*Fim/)
    block.flow_with_text = false
    assert.equal(canvas.inline, false)
    assert.deepEqual(previewContentBlocksForPage(3), [block])
    assert.equal(legacy.y, 42)
  })

  test(subject + ' deleting the copy selects the adjacent original ahead of the letterhead', () => {
    const { canvas, selectedCanvasBlock, canvasBlocks } = editor()
    const letterhead = canvas.add({ surface: 'first_page_header_html', ...(report && { is_hidden: true }) })
    const original = canvas.insert('qr_code')
    const copy = canvas.duplicate(original)
    canvas.remove(copy.id)
    assert.equal(selectedCanvasBlock.value, original)
    assert.deepEqual(canvasBlocks.value, [letterhead, original])
    canvas.remove(original.id)
    assert.equal(selectedCanvasBlock.value, report ? null : letterhead)
  })

  test(subject + ' library inserts a separate chart, image, signature, QR and stamp with the right fields', () => {
    const { canvas } = editor()
    const signature = canvas.insert('saved', { label: 'Directora', pdf_url: 'embedded', url: 'thumbnail' })
    assert.equal(signature.signature_image, 'embedded')
    assert.equal(signature.signature_name, 'Directora')
    assert.equal(signature.signature_line_style, 'solid')
    assert.equal(canvas.insert('lab').signature_title, 'Direcção técnica')
    assert.equal(canvas.insert('approval').signature_name, '{{lab_name}}')
    assert.equal(canvas.insert('client').signature_align, 'right')
    assert.equal(canvas.insert('image', 'chosen').image_url, 'chosen')
    assert.equal(canvas.insert('cover', 'chosen').image_fit, 'cover')
    assert.equal(canvas.insert('stamp').rotation_deg, report ? -8 : undefined)
    assert.equal(canvas.insert('qr_code').qr_content, report
      ? '{{document_code}} · {{customer_name}} · {{issue_date}}' : '{proposal_number} · {customer_name} · {issue_date}')
    const chart = canvas.insert('chart_snapshot', 'chosen')
    assert.equal(chart.chart_image_url, report ? 'chosen' : '')
    assert.deepEqual(chart.chart_values, report ? [18, 12, 9] : [3, 5, 8])
    chart.chart_colors[0] = 'changed'
    assert.notEqual(canvas.insert('chart_snapshot').chart_colors[0], 'changed')
  })

  test(subject + ' placement and layers preserve page scope, zero and identity across a draft replacement', async () => {
    const layout = ref({ canvas_blocks: [{ id: 'first' }, { id: 'first' }, { title: 'Sem código' }] })
    const { canvas, canvasBlocks, selectedCanvasBlock, normalizeCanvasBlockPlacements } = editor(layout)
    const ids = canvasBlocks.value.map(block => block.id)
    assert.equal(ids[0], 'first')
    assert.ok(ids.every(Boolean))
    assert.equal(new Set(ids).size, 3)
    layout.value = { canvas_blocks: [{ id: 'label', surface: 'content', z_index: 1 }, { id: 'old', surface: 'obsolete' }] }
    const block = canvas.add({ width: 32, page_scope: 'specific', page_number: 'bad' })
    await nextTick()
    assert.equal(block.page_number, 3)
    block.page_number = '5'
    await nextTick()
    assert.equal(block.page_number, 5)
    canvas.arrange('center')
    assert.equal(block.x, 34)
    canvas.arrange('wide')
    assert.deepEqual([block.width, block.x], [84, 8])
    canvas.arrange('bottom')
    assert.equal(block.y, 72)
    canvas.layer('back')
    assert.equal(block.z_index, 0)
    canvas.layer(1)
    assert.equal(block.z_index, 1)
    canvas.layer('front')
    assert.equal(block.z_index, 2)
    canvas.lockSurface('content', true)
    assert.equal(block.is_locked, true)
    assert.equal(canvasBlocks.value[0].is_locked, true)
    block.surface = 'footer_html'
    await nextTick()
    assert.equal(block.page_scope, 'all')
    assert.equal(block.page_number, null)
    normalizeCanvasBlockPlacements()
    assert.equal(canvasBlocks.value[1].surface, 'content')
    assert.equal(canvasBlocks.value[1].page_scope, 'first')
    layout.value = {}
    assert.deepEqual(canvasBlocks.value, [])
    assert.equal(selectedCanvasBlock.value, null)
  })
}

test('document previews use the physical sheet, with an independent display scale and stable page breaks', () => {
  const paper = readFileSync(new URL('../../resources/js/Components/report-studio/StudioPaper.vue', import.meta.url), 'utf8')
  const flow = readFileSync(new URL('../../resources/js/Components/report-studio/studio-flow-measure.vue', import.meta.url), 'utf8')
  assert.equal(reportStudioWorkbenchSource.match(/<StudioPaper/g).length, 2)
  assert.equal(proposalStudioWorkbenchSource.match(/<StudioPaper/g).length, 1)
  for (const editor of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.match(editor, /studioPageDimensions\(/)
    assert.match(editor, /studioPageMargins\(/)
  }
  assert.match(paper, /props\.dimensions\.width \* 96 \/ 25\.4/)
  assert.match(paper, /available\.value \/ pageWidth\.value/)
  assert.match(paper, /'--studio-zoom': scale/)
  assert.equal(reportStudioWorkbenchSource.match(/:rulers="view\.show_canvas_rulers"/g).length, 2)
  assert.match(paper, /white-space: nowrap/)
  assert.match(paper, /'--grid-step': grid \? grid \+ '%'/)
  assert.match(paper, /background-size: var\(--grid-step\) var\(--grid-step\)/)
  assert.doesNotMatch(reportStudioWorkbenchSource + proposalStudioWorkbenchSource, /previewGridStyle|canvasRulerMarks/)
  assert.match(flow, /collectFlowBlocks\(segment, scale\)/)
  assert.deepEqual(studioPageDimensions({ paper_size: 'custom', custom_page_width: '', custom_page_height: -1 }), { width: 210, height: 297 })
  assert.deepEqual(studioPageDimensions({ paper_size: 'Legal', orientation: 'L' }), { width: 356, height: 216 })
  assert.equal(studioPageMargins({ margin_top: 6, first_page_margin_top: null }, 1).top, studioPageMargins({ margin_top: 6 }, 2).top)
  assert.equal(studioPageMargins({ margin_top: 0 }, 2).top, '0%')
})

test('printable snippets contain native table cells in the generated document', () => {
  for (const [name, html] of Object.entries(studioTemplateTables)) {
    assert.match(html, /^<table .*<tbody><tr><td.*<\/td><\/tr><\/tbody><\/table>$/, name)
    assert.doesNotMatch(html, /DataTable/i)
  }
  const items = '<table><thead><tr><th>Serviço</th><th>Valor</th></tr></thead><tbody><tr><td>Ensaio</td><td>AOA 25.000,00</td></tr></tbody></table>'
  const summary = '<table><tbody><tr><td>Total</td><td>AOA 25.000,00</td></tr></tbody></table>'
  const layout = '{proposal_content}{ifnot:embedded_items_table}{items_table}{endif:embedded_items_table}{ifnot:embedded_summary_table}{summary_table}{endif:embedded_summary_table}'
  const values = { items_table: items, summary_table: summary }
  for (const body of ['{items_table}{{summary_table}}', '{if:missing}{items_table}{endif:missing}', '']) {
    const actual = proposalPreviewBody(layout, body, values)
    assert.equal(actual, items + summary)
    assert.match(actual, /<th>Serviço<\/th><th>Valor<\/th>/)
    assert.match(actual, /<td>Total<\/td><td>AOA 25\.000,00<\/td>/)
  }
  assert.equal(proposalPreviewBody('{proposal_content}{summary_table}', '{summary_table}', values), summary + summary)
  assert.match(studioTemplateTables.proposalEvidence, /\{proposal_acceptance_evidence\}.*\{proposal_authenticity\}/)
  for (const editor of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.doesNotMatch(editor.split('</script>')[0], /<DataTable\b/)
  }
})

test('all canvas surfaces share focus-scoped keyboard and cancellable pointer controls', () => {
  const layer = readFileSync(new URL('../../resources/js/Components/report-studio/StudioCanvasLayer.vue', import.meta.url), 'utf8')
  const paper = readFileSync(new URL('../../resources/js/Components/report-studio/StudioPaper.vue', import.meta.url), 'utf8')
  assert.equal(paper.match(/<StudioCanvasLayer /g).length, 3)
  for (const studio of [reportStudioWorkbenchSource, proposalStudioWorkbenchSource]) {
    assert.doesNotMatch(studio, /<StudioCanvasLayer /)
    assert.match(studio, /layers: layerOptions\.value/)
  }
  assert.match(layer, /:inert="disabled"/)
  assert.match(layer, /handle.setPointerCapture\(event.pointerId\)/)
  assert.match(layer, /requestAnimationFrame\(update\)/)
  assert.match(layer, /@pointercancel="finish\(\$event, true\)"/)
  assert.match(layer, /@lostpointercapture="finish\(\$event, true\)"/)
  assert.match(layer, /if \(cancel\) Object.assign\(drag.block, drag.origin\)/)
  assert.match(layer, /event.key === 'Escape'/)
  assert.equal(layer.match(/@keydown="keyboard\(\$event, block\)"/g).length, 2)
  assert.match(layer, /:aria-label="'Redimensionar '/)
  assert.doesNotMatch(layer, /window.addEventListener/)
})

const sheetGesture = {
  origin: { x: 5, y: 5, width: 20, min_height: 40 },
  peers: [], width: 500, height: 800, scale: 0.5, grid: 0, resize: false,
}

test('drag keeps document pixels distinct from percentages when zooming, fitting and resizing', () => {
  const move = studioBlockDrag(sheetGesture)
  assert.deepEqual(move(50, 40).values, { x: 15, y: 10 })
  assert.deepEqual(move(-100, -100).values, { x: 0, y: 0 })
  assert.deepEqual(move(700, 900).values, { x: 80, y: 97.5 })
  const fit = studioBlockDrag({ ...sheetGesture, grid: 4, resize: true })
  assert.deepEqual(fit(50, 20).values, { width: 32, min_height: 80 })
  assert.deepEqual(fit(50, 20, true).values, { width: 30, min_height: 80 })
  assert.deepEqual(fit(-500, -500).values, { width: 5, min_height: 0 })
  assert.deepEqual(fit(2000, 5000).values, { width: 95, min_height: 4000 })
  const full = studioBlockDrag({ ...sheetGesture, width: 1000, height: 1600, scale: 1, resize: true })
  assert.deepEqual(full(100, 40).values, fit(50, 20, true).values)
  assert.deepEqual(sheetGesture.origin, { x: 5, y: 5, width: 20, min_height: 40 })
})

test('snap compares all visible edges before moving and Alt releases either axis', () => {
  const peers = [
    { x: 17, y: 12, width: 20, min_height: 40 },
    { x: 16, y: 9, width: 20, min_height: 40 },
  ]
  const move = studioBlockDrag({ ...sheetGesture, peers })
  assert.deepEqual(move(50, 40), { values: { x: 16, y: 9 }, guides: { x: 16, y: 9 } })
  assert.deepEqual(move(50, 40, true), { values: { x: 15, y: 10 }, guides: {} })
  const resize = studioBlockDrag({ ...sheetGesture, peers, resize: true })
  assert.deepEqual(resize(50, 14), { values: { width: 31, min_height: 64 }, guides: { x: 36, y: 9 } })
})

test('both document previews use the same supported paint values, including transparent overlays', () => {
  assert.equal(safeCssColorValue('#fff8'), '#fff8')
  assert.equal(safeCssColorValue('#0757B580'), '#0757B580')
  assert.equal(safeCssColorValue('#12345', 'white'), 'white')
  assert.equal(safeCssColorValue('url(x)'), '')
  assert.equal(safeCssRepeatValue('repeat-y'), 'repeat-y')
  assert.equal(safeCssPositionValue('10% 25%'), '10% 25%')
  assert.equal(safeCssPositionValue('125% 5%'), 'center center')
  assert.equal(safeCssPositionValue('100.2% 25%'), 'center center')
  assert.equal(safeCssPositionValue('100.00% 25%'), '100.00% 25%')
  assert.equal(safeCssImageFitValue('contain'), 'contain')
  assert.equal(safeCssImageFitValue('unavailable'), 'cover')
})

test('editor view preferences belong to the active report and reset when replacing the schema', () => {
  const layout = ref({ show_canvas_grid: false, page_safe_area: false, snap_grid_size: '8', canvas_blocks: [] })
  const settings = { schema: () => layout.value, target: ref('content'), page: () => 1, surfaces: [{ value: 'content' }] }
  const { view } = useStudioBlocks({ ...settings, report: true })
  assert.equal(view.value.show_canvas_grid, false)
  assert.equal(view.value.page_safe_area, false)
  assert.equal(view.value.snap_grid_size, 8)
  assert.equal(view.value.show_canvas_rulers, true)
  view.value.snap_to_grid = false
  assert.equal(layout.value.snap_to_grid, false)
  const saved = layout.value
  layout.value = { canvas_blocks: [], snap_grid_size: 76, show_canvas_rulers: false }
  assert.equal(view.value.snap_grid_size, 24)
  assert.equal(view.value.show_canvas_rulers, false)
  assert.equal(view.value.snap_to_grid, true)
  assert.equal(saved.snap_to_grid, false)
  const proposal = useStudioBlocks(settings)
  assert.equal(proposal.view.value.snap_grid_size, 4)
  assert.equal('show_canvas_rulers' in proposal.view.value, false)
  proposal.view.value.snap_grid_size = 12
  assert.equal(layout.value.snap_grid_size, 24)
})

test('document panels use the native top layer with inline disclosure fallback and explicit focus return', () => {
  const tools = readFileSync(new URL('../../resources/js/Components/report-studio/StudioToolbox.vue', import.meta.url), 'utf8')
  assert.equal(reportStudioWorkbenchSource.match(/<StudioToolbox /g).length, 3)
  assert.equal(proposalStudioWorkbenchSource.match(/<StudioToolbox /g).length, 1)
  assert.match(tools, /Object.hasOwn\(HTMLElement.prototype, 'popover'\)/)
  assert.match(tools, /:popovertarget="native \? id : undefined"/)
  assert.match(tools, /:popover="native \? 'auto' : undefined"/)
  assert.match(tools, /role="group"/)
  assert.match(tools, /position-try-fallbacks: flip-block/)
  assert.match(tools, /:hidden="!native && !expanded"/)
  assert.match(tools, /trigger.value.focus\(\{ preventScroll: true \}\)/)
  assert.doesNotMatch(reportStudioWorkbenchSource, /studio-toolbar-menu|syncEditorPreferencesFromLayout/)
})

test('report editing responds to the room left by the sidebar and keeps document decoration off controls', () => {
  const [body, css] = reportStudioWorkbenchSource.split('<style>')
  assert.match(css, /container: composition \/ inline-size/)
  assert.match(css, /@container composition \(min-width: 1000px\)/)
  assert.match(css, /@container stage \(max-width: 512px\)/)
  assert.doesNotMatch(css, /#[\da-f]{3,8}\b|rgba?\(\s*\d|gradient\(|translateY|transition: all/i)
  assert.match(body, /aria-label="Título do objecto"/)
  assert.match(blockEditor, /canvas.report \? 'bloco' : 'objecto'/)
  for (const name of ['Bloquear', 'Desbloquear', 'Duplicar', 'Apagar']) {
    assert.match(blockEditor, new RegExp('aria-label="[^"]*'+name+' [^"]*\\+ noun'))
  }
  assert.match(body, /:aria-pressed="editorInspectorMode === mode.value"/)
  const list = readFileSync(new URL('../../resources/js/Components/report-studio/StudioBlockList.vue', import.meta.url), 'utf8')
  assert.match(list, /:aria-pressed="canvas.id === block.id"/)
  assert.match(list, /role="group"[\s\S]*'Camadas em ' : 'Edição de blocos em '/)
  assert.equal(body.match(/<StudioBlockList /g).length, 1)
  assert.match(blockEditor, /<StudioBlockList :canvas="canvas" :scopes="options.canvasContentScopeOptions"/)
  assert.match(body, /:aria-pressed="pdfWorkspaceSection === section.value"/)
  assert.match(body, /:aria-pressed="props.form.status === option.value"/)
  assert.equal(body.match(/:aria-pressed="preview(?:PageKind|DisplayMode)/g).length, 4)
})

test('variable and snippet insertion uses the selected section of the current document', () => {
  assert.match(blockLibrary, /<Combobox v-model="variable"/)
  assert.match(blockLibrary, /:disabled="!variable"/)
  assert.match(blockLibrary, /canvas.append\(variable.value\)/)
  for (const report of [true, false]) {
    const target = ref('content')
    const layout = ref({ canvas_blocks: [], body_html: 'Corpo' })
    const proposal = { content: 'Proposta' }
    const surfaces = studioBlockOptions().canvasSurfaceOptions
    const { canvas } = useStudioBlocks({ schema: () => layout.value, target, page: () => 1, surfaces, report, proposal })
    canvas.append('{customer_name}')
    assert.equal(proposal.content, report ? 'Proposta' : 'Proposta\n\n{customer_name}')
    assert.equal(layout.value.body_html, report ? 'Corpo\n\n{customer_name}' : 'Corpo')
    for (const surface of ['first_page_header_html', 'default_header_html', 'footer_html', 'styles_css']) {
      target.value = surface
      canvas.append('A')
      canvas.append('B')
      assert.equal(layout.value[surface], 'A\n\nB')
    }
    target.value = 'unknown'
    canvas.append('Ignore')
    assert.equal(layout.value.unknown, undefined)
    assert.deepEqual(layout.value.canvas_blocks, [])
  }
})

test('studio layers preserve explicit zero, scope and visibility without rearranging stored blocks', () => {
  const surfaces = ['content', 'first_page_header_html', 'default_header_html', 'footer_html'].map(value => ({ value }))
  for (const report of [true, false]) {
    const source = [
      { id: 'one', surface: 'content', z_index: 0 },
      { id: 'three', surface: 'content', page_scope: 'specific', page_number: 3 },
      { id: 'every', surface: 'content', page_scope: 'all', z_index: 3 },
      { id: 'next', surface: 'content', page_scope: 'following', z_index: 14 },
      { id: 'first-head', surface: 'first_page_header_html' },
      { id: 'next-head', surface: 'default_header_html' },
      { id: 'footer', surface: 'footer_html' },
    ]
    const schema = ref({ canvas_blocks: structuredClone(source) })
    const { canvas, previewContentBlocksForPage, previewFooterBlocks, previewHeaderBlocksForPage, selectedCanvasBlockId } =
      useStudioBlocks({ schema: () => schema.value, target: ref('content'), page: () => 1, surfaces, report })
    const ids = blocks => blocks.map(block => block.id)
    assert.deepEqual(ids(canvas.groups[0].blocks), ['next', 'three', 'every', 'one'])
    assert.deepEqual(ids(schema.value.canvas_blocks), ids(source))
    assert.deepEqual(ids(previewContentBlocksForPage(1)), ['one', 'every'])
    assert.deepEqual(ids(previewContentBlocksForPage(2)), ['every', 'next'])
    assert.deepEqual(ids(previewContentBlocksForPage(3)), ['three', 'every', 'next'])
    assert.deepEqual(ids(previewHeaderBlocksForPage(1)), ['first-head'])
    assert.deepEqual(ids(previewHeaderBlocksForPage(2)), ['next-head'])
    assert.deepEqual(ids(previewFooterBlocks.value), ['footer'])
    canvas.id = 'one'
    assert.equal(selectedCanvasBlockId.value, 'one')
    canvas.layer(20)
    assert.equal(canvas.groups[0].blocks[0].id, 'one')
    canvas.lockSurface('content', true)
    assert.ok(canvas.groups[0].blocks.every(block => block.is_locked))
    assert.equal(canvas.groups[1].blocks[0].is_locked, undefined)
    canvas.lockSurface('content', false)
    assert.equal(canvas.selected.is_locked, false)
    if (report) {
      canvas.selected.is_hidden = true
      assert.deepEqual(ids(previewContentBlocksForPage(1)), ['every'])
      assert.deepEqual(ids(canvas.groups[0].blocks), ['one', 'next', 'three', 'every'])
    }
  }
})

test('both editors crop image, background and page independently and roll back interrupted gestures', () => {
  assert.equal(mediaObjectFit('cover'), 'cover')
  assert.equal(mediaObjectFit('auto'), 'scale-down')
  assert.equal(mediaObjectFit('toString'), 'contain')
  assert.deepEqual(imagePositionCoordinates('28% top'), { x: 28, y: 0 })
  assert.deepEqual(imagePositionCoordinates('left 36%'), { x: 0, y: 36 })
  assert.deepEqual(imagePositionCoordinates('30% 60% 10%'), { x: 50, y: 50 })
  const focus = readFileSync(new URL('../../resources/js/Components/report-studio/StudioImageFocus.vue', import.meta.url), 'utf8')
  assert.match(focus, /@pointercancel="end"/)
  assert.match(focus, /@keydown.esc="end\(null\)"/)
  assert.match(focus, /accept && image.value === gesture.image/)
  assert.equal(focus.match(/<RangeInput /g).length, 2)
  assert.equal(focus.match(/aria-label="Foco (horizontal|vertical)"/g).length, 2)
  assert.match(blockEditor, /<StudioImageFocus [^>]*v-model="selectedCanvasBlock.image_position" :source="selectedCanvasBlock.image_url"/)
  assert.match(blockEditor, /<StudioImageFocus [^>]*v-model="selectedCanvasBlock.background_image_position" :source="selectedCanvasBlock.background_image"/)
  assert.match(blockEditor, /<BaseTextarea v-else v-model="selectedCanvasBlock.content_html" label="Conteúdo do bloco"/)
  for (const editor of [proposalStudioWorkbenchSource, reportStudioWorkbenchSource]) {
    assert.match(editor, /<StudioImageFocus [^>]*v-model="[^"]+\.background_position"/)
    assert.doesNotMatch(editor, /function imagePositionCoordinates|window.addEventListener\('pointermove'|focalDragState/)
  }
})
