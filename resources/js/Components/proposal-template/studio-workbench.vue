<script setup>
import StudioBlockEditor from '@/Components/report-studio/StudioBlockEditor.vue'
import StudioImageFocus from '@/Components/report-studio/StudioImageFocus.vue'
import StudioToolbox from '@/Components/report-studio/StudioToolbox.vue'
import { buildReportStudioPreviewCss } from '@/Support/report-studio-preview-styles.mjs'
import StudioPaper from '@/Components/report-studio/StudioPaper.vue'
import StudioBlockLibrary from '@/Components/report-studio/StudioBlockLibrary.vue'
import { studioBlockOptions, useStudioBlocks, useStudioPages } from '@/Composables/useStudioBlocks.mjs'
import PageHeader from '@/Components/plano/PageHeader.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { useFileDownload } from '@/Composables/useFileDownload'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { categories, getCategoryLabel } from '@/Components/proposal-template/catalogue'
import {
  pageSizeCatalog,
  studioPageMargins,
  studioPageDimensions,
  studioPageFormatLabel,
} from '@/Support/studio-page.mjs'
import { normalizedHexColor } from '@/Support/report-studio-chart-palette.mjs'
import { mediaAssetDocumentUrl } from '@/Support/report-studio-media-assets.mjs'
import { useStudioMedia } from '@/Composables/useStudioMedia'
import StudioImageSource from '@/Components/report-studio/StudioImageSource.vue'
import StudioMediaPicker from '@/Components/report-studio/StudioMediaPicker.vue'
import { inlineStudioBlock, studioBlockContent, interpolateStudioPreviewHtml, studioThemeColorReplacements, proposalPreviewBody } from '@/Support/report-studio-preview-html.mjs'
import { safePreviewCssUrl, safeCssColorValue, safeCssImageFitValue, safeCssRepeatValue, safeCssPositionValue } from '@/Support/report-studio-preview-safety.mjs'
import { computed, defineAsyncComponent, nextTick, ref, watch } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import {
  Undo2 as ArrowUturnLeftIcon,
  Paintbrush as PaintBrushIcon,
  Image as PhotoIcon,
  LayoutDashboard as RectangleGroupIcon,
  Sparkles as SparklesIcon,
} from '@lucide/vue'

const DocumentEditor = defineAsyncComponent(() => import('@/Components/tiptap-textarea.vue'))

const props = defineProps({
  template: Object,
  initialDraft: Object,
  preview: { type: Object, required: true },
  variables: { type: Object, required: true },
  presets: { type: Array, default: () => [] },
  studioUpload: Object,
  studioAssets: { type: Array, default: () => [] },
})

const page = usePage()
const editorLabel = key => trans('gestlab.general.labels.vap_proposal_templates.' + (props.template ? 'edit.' : 'create.') + key)
const backHref = computed(() => props.template
  ? route('vap-proposals.templates.show', props.template.id)
  : route('vap-proposals.templates.index'))
const section = ref('document')
const panels = { document: 'Modelo', blocks: 'Blocos', paper: 'Página e PDF', preview: 'Pré-visualização' }
const confirmation = ref(null)
const presetMenu = ref(null)
const errors = ref(null)
const pdf = useFileDownload()

function draft(source) {
  const layout = source.layout_schema ?? {}
  const settings = source.export_settings ?? {}
  return {
    name: source.name ?? '',
    category: source.category || 'general',
    description: source.description ?? '',
    theme_preset: source.theme_preset ?? 'corporate',
    is_active: source.is_active ?? true,
    content: source.content ?? (props.template ? '' : '<h2>Proposta comercial</h2><p>Esta proposta consolida o âmbito técnico, os serviços laboratoriais, as condições comerciais e os critérios de aceitação acordados com {customer_name}.</p><p>{items_table}</p><p>{summary_table}</p>'),
    layout_schema: {
      first_page_header_html: layout.first_page_header_html ?? (props.template ? '' : '<div style="border-bottom:1px solid #0f172a; padding-bottom:12px;"><h2 style="margin:0;">{{lab_name}}</h2><p style="margin-top:6px;">{{document_code}}</p></div>'),
      default_header_html: layout.default_header_html ?? (props.template ? '' : '<div style="font-size:10px;">{{document_code}} · {{customer_name}}</div>'),
      footer_html: layout.footer_html ?? (props.template ? '' : '<div style="font-size:9px; color:#334155;">Documento controlado · Página {PAGENO}/{nbpg}</div>'),
      styles_css: layout.styles_css ?? '',
      document_font_family: layout.document_font_family ?? '"Century Gothic", DejaVu Sans, sans-serif',
      variable_catalog: JSON.parse(JSON.stringify(layout.variable_catalog ?? [])),
      canvas_blocks: JSON.parse(JSON.stringify(layout.canvas_blocks ?? [])),
      page_background_color: layout.page_background_color ?? '#fffdf7',
      background_image_path: layout.background_image_path ?? '',
      background_size: layout.background_size ?? 'cover',
      background_position: layout.background_position ?? 'center center',
      background_repeat: layout.background_repeat ?? 'no-repeat',
      table_header_background: layout.table_header_background ?? '#143d37',
      table_header_text_color: layout.table_header_text_color ?? '#ffffff',
      table_border_color: layout.table_border_color ?? '#cbd5e1',
      table_font_size: layout.table_font_size ?? 10,
      table_cell_padding: layout.table_cell_padding ?? 8,
      table_summary_background: layout.table_summary_background ?? '#fffdf7',
      table_summary_text_color: layout.table_summary_text_color ?? '#15231f',
      table_summary_muted_color: layout.table_summary_muted_color ?? '#64748b',
    },
    export_settings: {
      paper_size: settings.paper_size === 'a4' ? 'A4' : settings.paper_size ?? 'A4',
      custom_page_width: settings.custom_page_width ?? null,
      custom_page_height: settings.custom_page_height ?? null,
      orientation: settings.orientation ?? 'P',
      margin_top: settings.margin_top ?? 22,
      margin_right: settings.margin_right ?? 14,
      margin_bottom: settings.margin_bottom ?? 18,
      margin_left: settings.margin_left ?? 14,
      first_page_margin_top: settings.first_page_margin_top ?? 56,
    },
  }
}

const form = useForm(draft(props.template ?? props.initialDraft ?? {}))
const categoryChoice = computed({
  get: () => categories.includes(form.category) ? form.category : 'custom',
  set: value => { form.category = value === 'custom' ? '' : value },
})

function selectPreset(preset) {
  const apply = () => {
    const values = draft(preset)
    if (props.template) values.name = form.name
    values.is_active = form.is_active
    Object.assign(form, values)
    form.clearErrors()
    selectedCanvasBlockId.value = null
    activePreviewPage.value = 1
    mediaAssetUrl.value = values.layout_schema.background_image_path
    presetMenu.value.open = false
    section.value = 'document'
    nextTick(() => document.getElementById('template-name')?.focus())
  }
  if (!props.template && !form.isDirty && !props.initialDraft) return apply()
  confirmation.value = {
    title: 'Aplicar ' + preset.name + '?',
    description: 'O conteúdo, a composição e os dados de impressão serão substituídos. O estado de activação será mantido.',
    confirm: 'Aplicar modelo', apply,
  }
}

function confirmChange() {
  const action = confirmation.value
  confirmation.value = null
  action?.apply()
}
const mediaAssetUrl = ref(form.layout_schema.background_image_path || '')
const snippetTarget = ref('content')
const previewDisplayMode = ref('paged')
const activePreviewPage = ref(1)
const media = useStudioMedia(() => props.studioAssets, 'proposal_studio', applyMediaPickerAsset)

const blockOptions = studioBlockOptions()
const { backgroundFitOptions, backgroundPositionOptions, canvasSurfaceOptions } = blockOptions

const snippetTargetOptions = [
  { value: 'content', label: 'Corpo da proposta' },
  { value: 'first_page_header_html', label: 'Cabeçalho da primeira página' },
  { value: 'default_header_html', label: 'Cabeçalho padrão' },
  { value: 'footer_html', label: 'Rodapé' },
  { value: 'styles_css', label: 'CSS adicional' },
]

const backgroundRepeatOptions = [
  { value: 'no-repeat', label: 'Sem repetição' },
  { value: 'repeat-x', label: 'Repetir horizontalmente' },
  { value: 'repeat-y', label: 'Repetir verticalmente' },
  { value: 'repeat', label: 'Repetir em mosaico' },
]

const themePresetOptions = [
  { value: 'corporate', label: 'Corporativo premium' },
  { value: 'compliance', label: 'Conformidade / ISO' },
  { value: 'field', label: 'Recolha e operações' },
  { value: 'minimal', label: 'Editorial minimalista' },
]

const pageFormatOptions = [
  { value: 'A4', label: 'A4' },
  { value: 'Letter', label: 'Letter' },
  { value: 'Legal', label: 'Legal' },
  { value: 'custom', label: 'Personalizado' },
]

const orientationOptions = [
  { value: 'P', label: 'Vertical' },
  { value: 'L', label: 'Horizontal' },
]

const documentFontOptions = [
  { value: '"Century Gothic", DejaVu Sans, sans-serif', label: 'Century Gothic' },
  { value: 'Aptos, DejaVu Sans, sans-serif', label: 'Aptos' },
  { value: 'Avenir Next, DejaVu Sans, sans-serif', label: 'Avenir Next' },
  { value: 'Georgia, DejaVu Serif, serif', label: 'Georgia editorial' },
  { value: 'DejaVu Sans, sans-serif', label: 'DejaVu Sans' },
]

const themeCatalog = {
  corporate: {
    accent: 'bg-[var(--ink)]',
    badge: 'Operacional',
    description: 'Visual executivo com capa forte, contraste alto e tabelas comerciais mais sóbrias.',
    styles: [
      'body{font-family:"Century Gothic",DejaVu Sans,sans-serif;color:#143d37;font-size:11px;line-height:1.6;}',
      'h1{font-size:28px;line-height:1.15;color:#143d37;margin:0 0 18px;font-weight:700;}',
      'h2{font-size:16px;color:#143d37;margin:24px 0 10px;font-weight:700;}',
      'p{margin:0 0 10px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th{background:#143d37;color:#fffdf7;font-size:10px;letter-spacing:0.04em;text-transform:uppercase;}',
      'th,td{border:1px solid #cbd5e1;padding:8px;vertical-align:top;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid #143d37;padding-bottom:12px;"><div><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#9a7a2f;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;color:#143d37;">Proposta {{document_code}}</h2></div><div style="text-align:right;font-size:10px;color:#58665f;"><div>{{customer_name}}</div><div>{{issue_date}}</div></div></div>',
    defaultHeaderHtml: '<div style="display:flex;justify-content:space-between;font-size:10px;color:#475569;"><span>{{document_code}}</span><span>{{customer_name}}</span></div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#334155;border-top:1px solid #cbd5e1;padding-top:6px;"><span>Documento controlado</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
  compliance: {
    accent: 'bg-[var(--success)]',
    badge: 'ISO 17025',
    description: 'Ênfase na decisão, rastreabilidade, incerteza e linguagem mais regulatória.',
    styles: [
      'body{font-family:"Century Gothic",DejaVu Sans,sans-serif;color:#052e16;font-size:11px;line-height:1.65;}',
      'h1{font-size:26px;color:#14532d;margin:0 0 18px;font-weight:700;}',
      'h2{font-size:15px;color:#14532d;margin:22px 0 10px;font-weight:700;}',
      'p{margin:0 0 10px;}',
      'ul{padding-left:18px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th{background:#14532d;color:#ffffff;font-size:10px;letter-spacing:0.05em;text-transform:uppercase;}',
      'th,td{border:1px solid #bbf7d0;padding:8px;vertical-align:top;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="border-bottom:2px solid #14532d;padding-bottom:12px;"><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#166534;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;color:#14532d;">Proposta técnica {{document_code}}</h2><p style="margin:8px 0 0;font-size:10px;color:#166534;">Decisão, conformidade e rastreabilidade documental</p></div>',
    defaultHeaderHtml: '<div style="display:flex;justify-content:space-between;font-size:10px;color:#166534;"><span>{{document_code}}</span><span>{{customer_name}}</span></div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#166534;border-top:1px solid #86efac;padding-top:6px;"><span>Regra de decisão e rastreabilidade</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
  field: {
    accent: 'bg-[var(--critical)]',
    badge: 'Campo e logística',
    description: 'Melhor para recolha, cadeia de custódia, recepção e operação fora do laboratório.',
    styles: [
      'body{font-family:"Century Gothic",DejaVu Sans,sans-serif;color:#7c2d12;font-size:11px;line-height:1.65;}',
      'h1{font-size:26px;color:#9a3412;margin:0 0 18px;font-weight:700;}',
      'h2{font-size:15px;color:#9a3412;margin:22px 0 10px;font-weight:700;}',
      'p{margin:0 0 10px;}',
      'ul{padding-left:18px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th{background:#9a3412;color:#ffffff;font-size:10px;letter-spacing:0.05em;text-transform:uppercase;}',
      'th,td{border:1px solid #fdba74;padding:8px;vertical-align:top;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid #9a3412;padding-bottom:12px;"><div><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#c2410c;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;color:#9a3412;">Operação de recolha {{document_code}}</h2></div><div style="text-align:right;font-size:10px;color:#c2410c;"><div>{{service_location}}</div><div>{{issue_date}}</div></div></div>',
    defaultHeaderHtml: '<div style="display:flex;justify-content:space-between;font-size:10px;color:#c2410c;"><span>{{document_code}}</span><span>Recolha / logística</span></div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#9a3412;border-top:1px solid #fdba74;padding-top:6px;"><span>Cadeia de custódia</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
  minimal: {
    accent: 'bg-[var(--action)]',
    badge: 'Editorial',
    description: 'Superfícies limpas, muito espaço em branco e menos ruído visual.',
    styles: [
      'body{font-family:"Century Gothic",DejaVu Sans,sans-serif;color:#111827;font-size:11px;line-height:1.7;}',
      'h1{font-size:30px;color:#111827;margin:0 0 22px;font-weight:600;}',
      'h2{font-size:15px;color:#111827;margin:24px 0 10px;font-weight:600;}',
      'p{margin:0 0 10px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th,td{border-bottom:1px solid #d1d5db;padding:8px 4px;vertical-align:top;}',
      'th{font-size:10px;color:#6b7280;letter-spacing:0.06em;text-transform:uppercase;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="padding-bottom:12px;border-bottom:1px solid #d1d5db;"><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#6b7280;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;">{{document_code}}</h2></div>',
    defaultHeaderHtml: '<div style="font-size:10px;color:#6b7280;">{{document_code}} · {{customer_name}}</div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#6b7280;border-top:1px solid #d1d5db;padding-top:6px;"><span>Documento controlado</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
}

const translatedPlaceholders = computed(() => Object.entries(props.variables).map(([value, label]) => ({ value, label })))

const mediaFieldLabelMap = {
  image_url: trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.fields.image_url'),
  background_image: trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.fields.background_image'),
  signature_image: trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.fields.signature_image'),
  chart_image_url: trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.fields.chart_image_url'),
}

function mediaFieldLabel(field) {
  return mediaFieldLabelMap[field] || String(field || '').replaceAll('_', ' ')
}

const mediaPickerTargetLabel = computed(() => {
  if (media.target.scope === 'document-background') {
    return trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.target.document_background')
  }

  if (media.target.scope === 'asset-url') {
    return trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.target.asset_url')
  }

  if (media.target.scope === 'selected-block') {
    return trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.target.selected_block', {
      field: mediaFieldLabel(media.target.field),
    })
  }

  return trans('gestlab.general.labels.vap_proposal_templates.studio.media_picker.target.selected')
})

const selectedThemePreset = computed(() => {
  return themeCatalog[form.theme_preset] ?? themeCatalog.corporate
})

const {
  view, canvasBlocks, selectedCanvasBlockId, selectedCanvasBlock, normalizeCanvasBlockPlacements, canvas,
} = useStudioBlocks({
  schema: () => form.layout_schema, proposal: form, target: snippetTarget, page: () => currentPreviewSegment.value,
  surfaces: canvasSurfaceOptions,
})

const previewReplacementMap = computed(() => ({
  ...studioThemeColorReplacements(page.props?.settings || {}),
  ...props.preview.values,
}))
const previewScopedCss = computed(() => buildReportStudioPreviewCss(form.layout_schema.styles_css, props.preview.documentBaseCss))

function interpolatePreviewHtml(value, scopedReplacements = {}) {
  return interpolateStudioPreviewHtml(value, {
    ...previewReplacementMap.value,
    ...scopedReplacements,
  })
}

const layerOptions = computed(() => ({
  canvas, content: block => studioBlockContent(block, interpolatePreviewHtml, canvas.report), interpolate: interpolatePreviewHtml,
  grid: view.value.snap_to_grid ? view.value.snap_grid_size : 0,
  disabled: Boolean(media.target || media.busy || confirmation.value),
}))

const previewSegments = computed(() => canvas.pages(
  proposalPreviewBody(props.preview.defaults.body_html, form.content, previewReplacementMap.value),
  block => inlineStudioBlock(block, layerOptions.value)))

const { previewPages, currentPreviewPage, currentPreviewSegment, visiblePreviewPages, recordFlowBreaks } =
  useStudioPages(previewSegments, activePreviewPage, previewDisplayMode)

const previewPageStyle = computed(() => {
  const image = safePreviewCssUrl(form.layout_schema.background_image_path)
  const settings = tableStyleSettings.value
  const baseStyle = {
    '--studio-document-font': form.layout_schema.document_font_family,
    '--studio-page-background-color': safeCssColorValue(form.layout_schema.page_background_color, '#fffdf7'),
    '--studio-table-summary-bg': safeCssColorValue(form.layout_schema.table_summary_background, '#fffdf7'),
    '--studio-table-summary-text-color': safeCssColorValue(form.layout_schema.table_summary_text_color, '#15231f'),
    '--studio-table-summary-muted-color': safeCssColorValue(form.layout_schema.table_summary_muted_color, '#64748b'),
    '--studio-table-header-bg': settings.table_header_background,
    '--studio-table-header-color': settings.table_header_text_color,
    '--studio-table-border-color': settings.table_border_color,
    '--studio-table-font-size': settings.table_font_size + 'px',
    '--studio-table-cell-padding': settings.table_cell_padding + 'px',
    backgroundColor: safeCssColorValue(form.layout_schema.page_background_color, '#fffdf7'),
    fontFamily: form.layout_schema.document_font_family || '"Century Gothic", DejaVu Sans, sans-serif',
  }

  return image
    ? {
        ...baseStyle,
        backgroundImage: image,
        backgroundSize: safeCssImageFitValue(form.layout_schema.background_size, 'cover'),
        backgroundPosition: safeCssPositionValue(form.layout_schema.background_position, 'center center'),
        backgroundRepeat: safeCssRepeatValue(form.layout_schema.background_repeat, 'no-repeat'),
      }
    : baseStyle
})

const previewPageDimensions = computed(() => studioPageDimensions(form.export_settings))
const paperOptions = computed(() => ({
  layers: layerOptions.value, total: previewPages.value.length || 1,
  dimensions: previewPageDimensions.value, pageStyle: previewPageStyle.value,
  margin: previewMarginStyleForPage, header: previewHeaderHtmlForPage, footer: previewFooterHtmlForPage,
  grid: view.value.show_canvas_grid ? view.value.snap_grid_size : 0, safeArea: view.value.page_safe_area,
}))
const previewPageFormatLabel = computed(() => studioPageFormatLabel(form.export_settings))

function previewMarginStyleForPage(pageNumber) {
  return studioPageMargins(form.export_settings, pageNumber)
}

const snippetLibrary = [
  {
    label: 'Capa institucional',
    description: 'Capa editorial com proposta, cliente e subtítulo.',
    html: `
<section style="padding:32px; border-radius:24px; background:#061f46; color:#fffdf7; margin-bottom:24px;">
  <div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">{{lab_name}}</div>
  <h1 style="margin:12px 0 0; font-size:28px;">Proposta {{proposal_number}}</h1>
  <p style="margin:12px 0 0; font-size:14px; opacity:0.88;">Âmbito preparado para {{customer_name}} com enquadramento técnico, comercial e documental.</p>
</section>`.trim(),
  },
  {
    label: 'Resumo executivo',
    description: 'Quadro com cliente, local e validade.',
    html: `
<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;">
  <div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;">
    <div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Cliente</div>
    <div style="margin-top:6px; font-weight:700;">{{customer_name}}</div>
  </div>
  <div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;">
    <div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Local</div>
    <div style="margin-top:6px; font-weight:700;">{{service_location}}</div>
  </div>
  <div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;">
    <div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Validade</div>
    <div style="margin-top:6px; font-weight:700;">{{expiry_date}}</div>
  </div>
</section>`.trim(),
  },
  {
    label: 'Bloco de decisão',
    description: 'Área para regra de decisão, âmbito ou condições de aceitação.',
    html: `
<section style="border-left:4px solid #1d4ed8; background:#eff6ff; padding:18px 20px; border-radius:18px; margin:20px 0;">
  <div style="font-size:11px; text-transform:uppercase; letter-spacing:0.16em; color:#9a7a2f; font-weight:700;">Regra de decisão</div>
  <p style="margin:10px 0 0; color:#0f172a;">Indique aqui os critérios de conformidade, incerteza ou aceitação acordados entre o laboratório e o cliente.</p>
</section>`.trim(),
  },
  {
    label: 'Tabela de serviços',
    description: 'Insere a tabela dinâmica de itens da proposta.',
    html: '<section style="margin:20px 0;">{items_table}</section>',
  },
  {
    label: 'Resumo financeiro',
    description: 'Insere a tabela de subtotal, desconto, imposto e total.',
    html: '<section style="margin:20px 0;">{summary_table}</section>',
  },
  {
    label: 'Assinaturas',
    description: 'Linhas de validação para laboratório e cliente.',
    html: `
<section style="margin-top:36px; display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:24px;">
  <div>
    <div style="border-top:1px solid #0f172a; padding-top:10px; font-size:11px; color:#475569;">Assinatura do laboratório</div>
  </div>
  <div>
    <div style="border-top:1px solid #0f172a; padding-top:10px; font-size:11px; color:#475569;">Aceitação do cliente</div>
  </div>
</section>`.trim(),
  },
  {
    label: 'Quebra de página',
    description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.',
    html: '<pagebreak />',
  },
]

function applyAssetToSelectedBlock(assetUrl, field = 'image_url') {
  if (!selectedCanvasBlock.value || !assetUrl) {
    return
  }

  selectedCanvasBlock.value[field] = assetUrl
}

function applyMediaPickerAsset(asset) {
  const assetUrl = mediaAssetDocumentUrl(asset)

  if (!assetUrl) {
    return
  }

  if (media.target.scope === 'asset-url') {
    mediaAssetUrl.value = assetUrl
  }

  if (media.target.scope === 'document-background') {
    form.layout_schema.background_image_path = assetUrl
    mediaAssetUrl.value = assetUrl
  }

  if (media.target.scope === 'selected-block') {
    applyAssetToSelectedBlock(assetUrl, media.target.field)
  }
}

function blockSurfaceLabel(surface) {
  return canvasSurfaceOptions.find((option) => option.value === surface)?.label ?? surface
}

function previewHeaderHtmlForPage(pageNumber) {
  const field = pageNumber === 1 ? 'first_page_header_html' : 'default_header_html'
  return interpolatePreviewHtml(form.layout_schema[field]?.trim() || props.preview.defaults[field], {
    PAGENO: String(pageNumber), nbpg: String(previewPages.value.length),
  })
}

function previewFooterHtmlForPage(pageNumber, totalPages) {
  return interpolatePreviewHtml(form.layout_schema.footer_html?.trim() || props.preview.defaults.footer_html, {
    PAGENO: String(pageNumber),
    nbpg: String(totalPages),
  })
}

function setPreviewPage(pageNumber) {
  activePreviewPage.value = clamp(pageNumber, 1, Math.max(previewPages.value.length, 1))
}

function stepPreviewPage(direction) {
  setPreviewPage(currentPreviewPage.value + direction)
}

function clamp(value, min, max) {
  return Math.min(max, Math.max(min, value))
}

const tableStyleSettings = computed(() => ({
  table_header_background: form.layout_schema.table_header_background || '#143d37',
  table_header_text_color: form.layout_schema.table_header_text_color || '#ffffff',
  table_border_color: form.layout_schema.table_border_color || '#cbd5e1',
  table_font_size: form.layout_schema.table_font_size || 10,
  table_cell_padding: form.layout_schema.table_cell_padding || 8,
}))

function colorInputValue(value, fallback = '#143d37') {
  return normalizedHexColor(value, fallback)
}

function tableStylesCss() {
  const settings = tableStyleSettings.value
  const generatedCss = [
    '/* studio-table-controls:start */',
    'table{width:100%;border-collapse:collapse;}',
    `th{background:${settings.table_header_background};color:${settings.table_header_text_color};font-size:${settings.table_font_size}px;letter-spacing:0.04em;text-transform:uppercase;}`,
    `th,td{border:1px solid ${settings.table_border_color};padding:${settings.table_cell_padding}px;vertical-align:top;}`,
    '/* studio-table-controls:end */',
  ].join('\n')

  const custom = String(form.layout_schema.styles_css || '')
    .replace(/\/\* studio-table-controls:start \*\/[\s\S]*?\/\* studio-table-controls:end \*\//, '')
    .trim()

  return [custom, generatedCss].filter(Boolean).join('\n\n')
}

function applyBackgroundImage() {
  form.layout_schema.background_image_path = mediaAssetUrl.value
}

function applyThemePreset(themeKey) {
  const theme = themeCatalog[themeKey]

  if (!theme) {
    return
  }

  form.theme_preset = themeKey
  form.layout_schema.styles_css = theme.styles

  if (!form.layout_schema.first_page_header_html || form.layout_schema.first_page_header_html.includes('{{lab_name}}')) {
    form.layout_schema.first_page_header_html = theme.firstPageHeaderHtml
  }

  if (!form.layout_schema.default_header_html || form.layout_schema.default_header_html.includes('{{document_code}}')) {
    form.layout_schema.default_header_html = theme.defaultHeaderHtml
  }

  if (!form.layout_schema.footer_html || form.layout_schema.footer_html.includes('{PAGENO}/{nbpg}')) {
    form.layout_schema.footer_html = theme.footerHtml
  }
}

function syncAssetUrlFromBackground() {
  mediaAssetUrl.value = form.layout_schema.background_image_path || ''
}

function documentPayload() {
  normalizeCanvasBlockPlacements()
  return {
    ...form.data(),
    category: form.category?.trim() || 'general',
    layout_schema: {
      ...form.layout_schema,
      styles_css: tableStylesCss(),
      variable_catalog: translatedPlaceholders.value,
    },
    export_settings: normalizedExportSettings(),
  }
}

function normalizedExportSettings() {
  return {
    paper_size: form.export_settings.paper_size || 'A4',
    custom_page_width: form.export_settings.paper_size === 'custom' ? Number(form.export_settings.custom_page_width || 0) : null,
    custom_page_height: form.export_settings.paper_size === 'custom' ? Number(form.export_settings.custom_page_height || 0) : null,
    orientation: form.export_settings.orientation || 'P',
    margin_top: Number(form.export_settings.margin_top || 0),
    margin_right: Number(form.export_settings.margin_right || 0),
    margin_bottom: Number(form.export_settings.margin_bottom || 0),
    margin_left: Number(form.export_settings.margin_left || 0),
    first_page_margin_top: Number(form.export_settings.first_page_margin_top || 0),
  }
}

function ensureCustomPageDefaults() {
  if (!Number.isFinite(Number(form.export_settings.custom_page_width)) || Number(form.export_settings.custom_page_width) < 50) {
    form.export_settings.custom_page_width = pageSizeCatalog.A4.width
  }

  if (!Number.isFinite(Number(form.export_settings.custom_page_height)) || Number(form.export_settings.custom_page_height) < 50) {
    form.export_settings.custom_page_height = pageSizeCatalog.A4.height
  }
}

watch(() => form.export_settings.paper_size, (paperSize) => {
  if (paperSize === 'custom') {
    ensureCustomPageDefaults()
  }
}, { immediate: true })

async function previewDraftPdf() {
  if (pdf.processing.value || form.processing) return
  await pdf.download(route('vap-proposals.templates.preview-draft-pdf'), {
    method: 'POST',
    headers: {
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
      'Content-Type': 'application/json',
    },
    body: JSON.stringify(documentPayload()),
  })
}

function submit() {
  if (form.processing || pdf.processing.value) return
  form.clearErrors()
  function showErrors() {
    const key = Object.keys(form.errors)[0] || ''
    section.value = key.includes('canvas_blocks') ? 'blocks'
      : key.startsWith('layout_schema') || key.startsWith('export_settings') ? 'paper' : 'document'
    nextTick(() => errors.value?.focus())
  }
  if (!form.name?.trim()) {
    form.setError('name', 'Indique um nome para o modelo.')
    showErrors()
    return
  }
  const options = {
    preserveScroll: 'errors',
    onError: showErrors,
    onNetworkError() {
      form.setError('request', 'Não foi possível confirmar a gravação. Verifique a ligação e consulte a biblioteca antes de repetir.')
      showErrors()
      return false
    },
  }
  form.transform(documentPayload)
  if (props.template) form.put(route('vap-proposals.templates.update', props.template.id), options)
  else form.post(route('vap-proposals.templates.store'), options)
}
</script>

<template>
  <div class="pl-page grid min-w-0 grid-cols-1 gap-4">
    <component :is="'style'" v-text="previewScopedCss" />
    <PageHeader :trail="[{ title: $t('gestlab.general.labels.vap_proposal_templates.title'), url: route('vap-proposals.templates.index') }, { title: editorLabel('studio_title') }]"
      :title="editorLabel('studio_title')" :lede="props.template?.name || editorLabel('studio_intro')">
      <template #actions>
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="router.visit(backHref)">
          <ArrowUturnLeftIcon class="size-4" aria-hidden="true" />{{ editorLabel('back_label') }}
        </button>
        <button type="button" class="ds-button ds-button-secondary" :disabled="pdf.processing.value || form.processing" @click="previewDraftPdf">
          {{ pdf.processing.value ? trans('gestlab.general.labels.vap_proposal_templates.studio.draft_preview.generating') : trans('gestlab.general.labels.vap_proposal_templates.studio.draft_preview.action') }}
        </button>
        <button type="button" class="ds-button ds-button-primary" :disabled="form.processing || pdf.processing.value" @click="submit">
          {{ form.processing ? 'A guardar…' : editorLabel('submit_label') }}
        </button>
      </template>
    </PageHeader>
    <div v-if="form.hasErrors" ref="errors" tabindex="-1" role="alert" class="ds-field-error p-3">
      <strong>Não foi possível guardar o modelo.</strong>
      <p v-for="(message, field) in form.errors" :key="field">{{ message }}</p>
    </div>
    <p v-if="pdf.error.value" class="ds-field-error" role="alert">{{ pdf.error.value }}</p>
    <nav class="grid grid-cols-2 gap-2 md:flex md:flex-wrap md:items-center" aria-label="Secções do modelo">
      <button v-for="(label, key) in panels" :key="key" type="button"
        class="ds-button" :class="section === key ? 'ds-button-primary' : 'ds-button-secondary'"
        :aria-current="section === key ? 'step' : undefined" @click="section = key">{{ label }}</button>
      <span class="ds-copy col-span-2 text-right md:ml-auto" role="status">{{ form.isDirty ? 'Alterações por guardar' : 'Sem alterações' }}</span>
    </nav>
    <section :hidden="section !== 'document'" class="grid min-w-0 items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.45fr)]">
      <div class="grid min-w-0 gap-4">
        <details v-if="props.presets.length" ref="presetMenu" class="ds-panel p-4">
          <summary class="cursor-pointer font-semibold">{{ $t('gestlab.general.labels.vap_proposal_templates.surface.presets') }}</summary>
          <div class="mt-3 grid gap-3">
            <article v-for="preset in presets" :key="preset.slug" class="grid gap-2 border-t border-[var(--pl-line)] pt-3">
              <h3 class="font-semibold">{{ preset.name }}</h3>
              <p class="ds-copy">{{ preset.description }}</p>
              <button class="ds-button ds-button-secondary justify-self-start" type="button" @click="selectPreset(preset)">
                {{ editorLabel('preset_action_label') }}<span class="sr-only"> · {{ preset.name }}</span>
              </button>
            </article>
          </div>
        </details>
        <div class="ds-panel p-4">
          <div class="grid gap-4 sm:grid-cols-2">
            <div class="sm:col-span-2">
              <BaseInput id="template-name" v-model="form.name" label="Nome do modelo" maxlength="255" required :error="form.errors.name"
                @update:model-value="form.clearErrors('name')" />
            </div>
            <div>
              <BaseSelect v-model="categoryChoice" label="Categoria" :error="categoryChoice !== 'custom' ? form.errors.category : ''">
                <option v-for="category in categories" :key="category" :value="category">{{ getCategoryLabel(category) }}</option>
                <option value="custom">Personalizada</option>
              </BaseSelect>
              <BaseInput v-if="categoryChoice === 'custom'" v-model="form.category" label="Nome da categoria"
                maxlength="100" :error="form.errors.category" />
            </div>
            <BaseSelect v-model="form.theme_preset" label="Tema visual" :options="themePresetOptions" :error="form.errors.theme_preset" />
            <div class="flex items-end">
              <label class="inline-flex items-center gap-3 rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-300">
                <CheckboxInput v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-primary-700 focus:ring-primary-500 dark:border-slate-600" />
                Modelo activo para novas propostas
              </label>
            </div>
          </div>

          <div class="mt-5">
            <BaseTextarea v-model="form.description" label="Descrição operacional" rows="3" maxlength="5000" :error="form.errors.description" />
          </div>

          <details class="mt-4 border-t border-[var(--pl-line)] pt-4">
            <summary class="cursor-pointer font-semibold">Personalizar a apresentação</summary>
            <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
              <div>
                <div class="inline-flex rounded-full bg-white/80 px-3 py-1 text-xs font-semibold text-slate-700 shadow-sm dark:bg-slate-900 dark:text-slate-200">
                  {{ selectedThemePreset.badge }}
                </div>
                <h3 class="mt-3 text-base font-semibold text-slate-900 dark:text-slate-100">Direcção visual</h3>
                <p class="mt-1 max-w-2xl text-sm text-slate-600 dark:text-slate-400">
                  {{ selectedThemePreset.description }}
                </p>
              </div>
              <button
                type="button"
                @click="applyThemePreset(form.theme_preset)"
                class="inline-flex items-center justify-center rounded-2xl border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-white dark:border-slate-600 dark:text-slate-200 dark:hover:bg-slate-900"
              >
                Aplicar tema à composição
              </button>
            </div>
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
              <button
                v-for="option in themePresetOptions"
                :key="option.value"
                type="button"
                @click="applyThemePreset(option.value)"
                class="group rounded-2xl border px-4 py-4 text-left transition"
                :class="form.theme_preset === option.value
                  ? 'border-primary-500 bg-primary-50 dark:border-primary-400 dark:bg-primary-500/10'
                  : 'border-slate-200 bg-white hover:border-slate-300 dark:border-slate-700 dark:bg-slate-900/60 dark:hover:border-slate-600'"
              >
                <div class="h-2.5 rounded-full" :class="themeCatalog[option.value].accent" />
                <div class="mt-4 text-sm font-semibold text-slate-900 dark:text-slate-100">{{ option.label }}</div>
                <p class="mt-1 text-xs leading-5 text-slate-600 dark:text-slate-400">{{ themeCatalog[option.value].description }}</p>
              </button>
            </div>
          </details>
        </div>
      </div>
      <section class="ds-panel min-w-0 p-4">
        <h2 class="pl-d3 mb-4">Conteúdo da proposta</h2>
        <DocumentEditor v-model="form.content" />
        <p v-if="form.errors.content" class="ds-field-error mt-2">{{ form.errors.content }}</p>
      </section>
    </section>

    <section v-if="section === 'blocks'" class="ds-panel min-w-0 p-4">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
      <div>
        <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Blocos de composição</h2>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">
          Escolha onde inserir o bloco. Ajuste a posição na pré-visualização.
        </p>
      </div>
      <div class="lg:w-72">
        <BaseSelect v-model="snippetTarget" label="Superfície alvo" :options="snippetTargetOptions" />
      </div>
    </div>

    <StudioBlockLibrary v-model="mediaAssetUrl" :canvas="canvas" :media="media" :snippets="snippetLibrary"
        :surface="snippetTarget" :variables="translatedPlaceholders" @background="applyBackgroundImage" />

      <StudioBlockEditor :canvas="canvas" :options="blockOptions" :media="media" :errors="form.errors" />
    </section>

    <section v-if="section === 'paper'" class="grid min-w-0 items-start gap-4 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
      <div class="ds-panel p-4">
        <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Composição multipágina</h2>
        <div class="mt-4 space-y-4">
          <label class="block text-sm text-slate-700 dark:text-slate-300">Fonte do documento
            <BaseSelect v-model="form.layout_schema.document_font_family" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
              <option v-for="option in documentFontOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
            </BaseSelect>
          </label>
          <div>
            <BaseTextarea v-model="form.layout_schema.first_page_header_html" label="Cabeçalho da primeira página" rows="4" spellcheck="false" :error="form.errors['layout_schema.first_page_header_html']" />
          </div>
          <div>
            <BaseTextarea v-model="form.layout_schema.default_header_html" label="Cabeçalho padrão" rows="3" spellcheck="false" :error="form.errors['layout_schema.default_header_html']" />
          </div>
          <div>
            <BaseTextarea v-model="form.layout_schema.footer_html" label="Rodapé" rows="3" spellcheck="false" :error="form.errors['layout_schema.footer_html']" />
          </div>
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="text-sm text-slate-700 dark:text-slate-300 sm:col-span-2">Cor da página
              <div class="mt-2 flex gap-2">
                <ColorInput :value="colorInputValue(form.layout_schema.page_background_color, '#fffdf7')" type="color" class="h-12 w-14 rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" @input="form.layout_schema.page_background_color = $event.target.value" />
                <BaseInput v-model="form.layout_schema.page_background_color" type="text" placeholder="#fffdf7" class="block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
              </div>
            </label>
            <label class="text-sm text-slate-700 dark:text-slate-300">Fundo
              <StudioImageSource v-model="form.layout_schema.background_image_path" label="Fundo do documento" @change="syncAssetUrlFromBackground" />
            </label>
            <div class="flex items-end gap-2">
              <button
                type="button"
                @click="media.open('document-background')"
                class="inline-flex flex-1 items-center justify-center rounded-2xl bg-primary-700 px-4 py-3 text-sm font-semibold text-white shadow-lg shadow-primary-700/15 transition hover:bg-primary-800 dark:bg-primary-500 dark:hover:bg-primary-400"
              >
                Galeria / carregamento
              </button>
              <button
                type="button"
                @click="syncAssetUrlFromBackground"
                class="inline-flex flex-1 items-center justify-center rounded-2xl border border-slate-300 px-4 py-3 text-sm font-medium text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
              >
                Sincronizar
              </button>
            </div>
            <label class="text-sm text-slate-700 dark:text-slate-300">Ajuste do fundo
              <BaseSelect v-model="form.layout_schema.background_size" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
                <option v-for="option in backgroundFitOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </BaseSelect>
            </label>
            <label class="text-sm text-slate-700 dark:text-slate-300">Posição
              <BaseSelect v-model="form.layout_schema.background_position" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
                <option v-if="form.layout_schema.background_position?.includes('%') && !backgroundPositionOptions.some(option => option.value === form.layout_schema.background_position)" :value="form.layout_schema.background_position">Personalizada ({{ form.layout_schema.background_position }})</option>
                <option v-for="option in backgroundPositionOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </BaseSelect>
            </label>
            <StudioImageFocus v-if="form.layout_schema.background_image_path" v-model="form.layout_schema.background_position"
              :source="form.layout_schema.background_image_path" :fit="form.layout_schema.background_size || 'cover'" alt="Fundo do documento" />
            <label class="text-sm text-slate-700 dark:text-slate-300">Repetição
              <BaseSelect v-model="form.layout_schema.background_repeat" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
                <option v-for="option in backgroundRepeatOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </BaseSelect>
            </label>
          </div>
          <div>
            <BaseTextarea v-model="form.layout_schema.styles_css" label="CSS adicional" rows="5" spellcheck="false" :error="form.errors['layout_schema.styles_css']" />
          </div>
          <div class="rounded-2xl border border-slate-200 bg-slate-50/80 p-4 dark:border-slate-700 dark:bg-slate-950/40">
            <div class="flex items-start justify-between gap-3">
              <div>
                <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">Tabelas da proposta</h3>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Personalize cabeçalhos, bordas e densidade. O CSS gerado é persistido e sai no PDF.</p>
              </div>
              <button type="button" @click="form.layout_schema.styles_css = tableStylesCss()" class="rounded-2xl bg-primary-900 px-3 py-2 text-xs font-semibold text-white transition hover:bg-primary-800 dark:bg-primary-600 dark:hover:bg-primary-500">
                Aplicar
              </button>
          </div>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
              <label class="text-xs font-medium text-slate-600 dark:text-slate-300">Fundo do cabeçalho
                <ColorInput v-model="form.layout_schema.table_header_background" type="color" class="mt-2 h-11 w-full rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
              </label>
              <label class="text-xs font-medium text-slate-600 dark:text-slate-300">Texto do cabeçalho
                <ColorInput v-model="form.layout_schema.table_header_text_color" type="color" class="mt-2 h-11 w-full rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
              </label>
              <label class="text-xs font-medium text-slate-600 dark:text-slate-300">Cor das bordas
                <ColorInput v-model="form.layout_schema.table_border_color" type="color" class="mt-2 h-11 w-full rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
              </label>
              <label class="text-xs font-medium text-slate-600 dark:text-slate-300">Tamanho do texto
                <BaseInput v-model="form.layout_schema.table_font_size" type="number" min="8" max="16" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
              </label>
              <label class="text-xs font-medium text-slate-600 dark:text-slate-300 sm:col-span-2">Espaçamento interno
                <BaseInput v-model="form.layout_schema.table_cell_padding" type="number" min="2" max="24" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
              </label>
            </div>
          </div>
        </div>
      </div>

      <div class="ds-panel p-4">
        <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Exportação</h2>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
          <label class="text-sm text-slate-700 dark:text-slate-300">Formato
            <BaseSelect v-model="form.export_settings.paper_size" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
              <option v-for="option in pageFormatOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
            </BaseSelect>
          </label>
          <label v-if="form.export_settings.paper_size === 'custom'" class="text-sm text-slate-700 dark:text-slate-300">Largura (mm)
            <BaseInput v-model.number="form.export_settings.custom_page_width" type="number" min="50" max="2000" step="1" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
          <label v-if="form.export_settings.paper_size === 'custom'" class="text-sm text-slate-700 dark:text-slate-300">Altura (mm)
            <BaseInput v-model.number="form.export_settings.custom_page_height" type="number" min="50" max="2000" step="1" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
          <label class="text-sm text-slate-700 dark:text-slate-300">Orientação
            <BaseSelect v-model="form.export_settings.orientation" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100">
              <option v-for="option in orientationOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
            </BaseSelect>
          </label>
          <label class="text-sm text-slate-700 dark:text-slate-300">Margem superior
            <BaseInput v-model="form.export_settings.margin_top" type="number" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
          <label class="text-sm text-slate-700 dark:text-slate-300">Margem direita
            <BaseInput v-model="form.export_settings.margin_right" type="number" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
          <label class="text-sm text-slate-700 dark:text-slate-300">Margem inferior
            <BaseInput v-model="form.export_settings.margin_bottom" type="number" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
          <label class="text-sm text-slate-700 dark:text-slate-300">Margem esquerda
            <BaseInput v-model="form.export_settings.margin_left" type="number" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
          <label class="text-sm text-slate-700 dark:text-slate-300 sm:col-span-2">Margem superior da primeira página
            <BaseInput v-model="form.export_settings.first_page_margin_top" type="number" class="mt-2 block w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
          </label>
        </div>
      </div>
    </section>

    <DraftGuard :dirty="form.isDirty" description="As alterações a este modelo serão perdidas." />
    <ConfirmDialog v-if="confirmation" :title="confirmation.title" :description="confirmation.description"
      :confirm="confirmation.confirm" variant="warning" @confirmed="confirmChange" @canceled="confirmation = null" />
    <div v-if="section === 'preview' || section === 'blocks'" class="ds-panel overflow-clip">
      <div class="p-4">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold">Pré-visualização da proposta</h2>
          <p class="ds-copy">Dados de exemplo. Confirme as quebras de página e as margens no PDF.</p>
        </div>
      </div>
      <div class="proposal-sheet-tools mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[var(--pl-line)] py-3">
        <StudioToolbox label="Vista" :view="view" />
        <p class="text-sm" aria-live="polite">
          {{ previewPageFormatLabel }} · {{ previewPages.length }} {{ previewPages.length === 1 ? 'página' : 'páginas' }}
        </p>
        <button v-if="previewPages.length > 1" type="button" class="ds-button ds-button-secondary"
          :aria-pressed="previewDisplayMode === 'all'"
          @click="previewDisplayMode = previewDisplayMode === 'all' ? 'paged' : 'all'">
          Mostrar todas as páginas
        </button>
        <nav v-if="previewPages.length > 1 && previewDisplayMode === 'paged'" aria-label="Páginas da proposta"
          class="flex flex-wrap items-center gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="currentPreviewPage <= 1"
            @click="stepPreviewPage(-1)">Anterior</button>
          <BaseSelect aria-label="Página" :model-value="currentPreviewPage" @update:model-value="setPreviewPage">
            <option v-for="number in previewPages.length" :key="number" :value="number">{{ number }} / {{ previewPages.length }}</option>
          </BaseSelect>
          <button type="button" class="ds-button ds-button-secondary" :disabled="currentPreviewPage >= previewPages.length"
            @click="stepPreviewPage(1)">Seguinte</button>
        </nav>
      </div>

      <div class="min-w-0 space-y-4 border border-[var(--pl-line)] bg-[var(--pl-layer)] p-2 sm:p-4">
        <StudioPaper v-for="(page, index) in visiblePreviewPages" :key="page.pageNumber" :page="page"
          v-bind="paperOptions" :segments="index === 0 ? previewSegments : undefined"
          @measured="recordFlowBreaks('preview', $event)" />
      </div>

      </div>
    </div>

    <StudioMediaPicker v-if="media.target" :media="media" :label="mediaPickerTargetLabel" />
    <div v-else-if="media.error || media.busy" class="fixed inset-x-4 bottom-4 z-50 mx-auto flex max-w-xl items-center justify-between gap-3 border border-[var(--pl-line)] bg-[var(--pl-bg)] p-4 text-sm">
      <p v-if="media.error" role="alert" class="text-[var(--pl-bad)]">{{ media.error }}</p>
      <p v-else role="status">{{ media.progress == null ? 'A preparar a imagem…' : 'A carregar ' + media.progress + '%' }}</p>
      <button v-if="media.error" type="button" class="ds-button ds-button-secondary" @click="media.close">Fechar</button>
    </div>
  </div>
</template>

<style scoped>
@media (min-width: 1024px) and (min-height: 640px) {
  .proposal-sheet-tools {
    position: sticky;
    top: var(--topbar-height);
    z-index: 30;
    background: var(--pl-bg);
  }
}
</style>
