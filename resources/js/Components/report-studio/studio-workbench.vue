<script setup>
import StudioBlockEditor from '@/Components/report-studio/StudioBlockEditor.vue'
import StudioImageFocus from '@/Components/report-studio/StudioImageFocus.vue'
import { mediaObjectFit } from '@/Support/report-studio-image-position.mjs'
import StudioBlockList from '@/Components/report-studio/StudioBlockList.vue'
import StudioToolbox from '@/Components/report-studio/StudioToolbox.vue'
import { numericSetting, pageSizeCatalog, studioPageDimensions, studioPageFormatLabel, studioPageMargins } from '@/Support/studio-page.mjs'
import StudioPaper from '@/Components/report-studio/StudioPaper.vue'
import StudioBlockLibrary from '@/Components/report-studio/StudioBlockLibrary.vue'
import { studioBlockOptions, useStudioBlocks, useStudioPages } from '@/Composables/useStudioBlocks.mjs'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import StudioChoices from '@/Components/report-studio/StudioChoices.vue'
import { normalizedHexColor } from '@/Support/report-studio-chart-palette.mjs'
import {
  studioTemplateTables,
  inlineStudioBlock, studioBlockContent, interpolateStudioPreviewHtml,
  isStudioConditionalPlaceholderKey,
  normaliseStudioPreviewPlaceholderToken,
  normalizeStudioPreviewReplacements,
  studioPlaceholderTokenPattern,
  studioThemeColorReplacements,
} from '@/Support/report-studio-preview-html.mjs'
import { safePreviewCssUrl, safeCssColorValue, safeCssImageFitValue, safeCssRepeatValue, safeCssPositionValue } from '@/Support/report-studio-preview-safety.mjs'
import { buildReportStudioPreviewCss } from '@/Support/report-studio-preview-styles.mjs'
import { mediaAssetDocumentUrl } from '@/Support/report-studio-media-assets.mjs'
import { useStudioMedia } from '@/Composables/useStudioMedia'
import StudioImageSource from '@/Components/report-studio/StudioImageSource.vue'
import StudioMediaPicker from '@/Components/report-studio/StudioMediaPicker.vue'
import StudioImageUpload from '@/Components/report-studio/StudioImageUpload.vue'
import axios from '@/lib/http'
import { computed, defineAsyncComponent, ref, shallowRef, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { trans } from 'laravel-vue-i18n'
import {
  ArrowDown, ArrowUp, ChevronLeft, ChevronRight,
  Copy as DocumentDuplicateIcon,
  Eye as EyeIcon,
  EyeOff as EyeSlashIcon,
  Lock as LockClosedIcon,
  LockOpen as LockOpenIcon,
  Paintbrush as PaintBrushIcon,
  Image as PhotoIcon,
  LayoutDashboard as RectangleGroupIcon,
  Sparkles as SparklesIcon,
  Trash2 as TrashIcon,
} from '@lucide/vue'

const DocumentEditor = defineAsyncComponent(() => import('@/Components/tiptap-textarea.vue'))

const props = defineProps({
  form: {
    type: Object,
    required: true,
  },
  layoutSchema: {
    type: Object,
    required: true,
  },
  exportSettings: {
    type: Object,
    required: true,
  },
  placeholders: {
    type: Array,
    default: () => [],
  },
  presets: {
    type: Array,
    default: () => [],
  },
  // The controlled-document stylesheet the server prints with, so the canvas draws the same blocks.
  documentBaseCss: {
    type: String,
    default: '',
  },
  submitLabel: {
    type: String,
    default: 'Guardar modelo',
  },
  initialDraftLabel: {
    type: String,
    default: '',
  },
  previewReplacements: {
    type: Object,
    default: () => ({}),
  },
  previewPdfHref: {
    type: String,
    default: '',
  },
  draftPreviewHref: {
    type: String,
    default: '',
  },
  assetLibrary: {
    type: Array,
    default: () => [],
  },
  rendererCapabilities: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['submit', 'update:studio-type'])
const page = usePage()

const mediaAssetUrl = ref(props.layoutSchema.background_image_path || '')
const snippetTarget = ref('content')
const previewMode = ref('first-page')
const previewDisplayMode = ref('paged')
const activePreviewPage = ref(1)
const media = useStudioMedia(() => props.assetLibrary, 'report_studio', applyMediaPickerAsset)
const activeStudioPane = ref('setup')
const editorRailMode = ref('layers')
const editorInspectorMode = ref('layout')
const canvasZoom = ref(0)
const pdfWorkspaceSection = ref('surfaces')
const advancedCompositionOpen = ref(false)
const draftPreviewBusy = ref(false)
const draftPreviewError = ref('')

function studioCopy(key, replacements = {}, fallback = '') {
  const translationKey = `gestlab.general.labels.vap_report_studios.studio.${key}`
  const translated = trans(translationKey, replacements)

  return translated === translationKey ? fallback : translated
}

const blockOptions = studioBlockOptions(studioCopy)
const { backgroundFitOptions, backgroundPositionOptions, imagePositionOptions, canvasSurfaceOptions, canvasContentScopeOptions, blockKindOptions, chartTypeOptions, canvasShadowPresets } = blockOptions

const canvasZoomOptions = [
  { value: 0.72, label: '72%' },
  { value: 0.86, label: '86%' },
  { value: 0, label: studioCopy('zoom.fit', {}, 'Ajustar') },
  { value: 1, label: '100%' },
  { value: 1.12, label: '112%' },
]

const studioPanes = [
  { value: 'setup', label: studioCopy('panes.setup.label', {}, 'Configurar'), description: studioCopy('panes.setup.description', {}, 'Modelo, predefinição, tipo e tema') },
  { value: 'compose', label: studioCopy('panes.compose.label', {}, 'Compor'), description: studioCopy('panes.compose.description', {}, 'Conteúdo, blocos e multimédia') },
  { value: 'pdf', label: studioCopy('panes.pdf.label', {}, 'PDF'), description: studioCopy('panes.pdf.description', {}, 'Páginas, margens e saída') },
  { value: 'preview', label: studioCopy('panes.preview.label', {}, 'Pré-visualizar'), description: studioCopy('panes.preview.description', {}, 'Conferir saída antes de guardar') },
]

function selectStudioPane(value, event) {
  if (activeStudioPane.value === value) return
  activeStudioPane.value = value

  const navigation = event.currentTarget.closest('nav')
  if (navigation.getBoundingClientRect().bottom > window.innerHeight / 2) {
    navigation.scrollIntoView({ block: 'start', behavior: 'instant' })
  }
}


const pdfWorkspaceSections = [
  { value: 'surfaces', label: studioCopy('pdf_sections.surfaces.label', {}, 'Estrutura'), description: studioCopy('pdf_sections.surfaces.description', {}, 'Cabeçalhos, rodapé e fundo') },
  { value: 'tables', label: studioCopy('pdf_sections.tables.label', {}, 'Tabelas'), description: studioCopy('pdf_sections.tables.description', {}, 'Leitura e densidade técnica') },
  { value: 'page', label: studioCopy('pdf_sections.page.label', {}, 'Página'), description: studioCopy('pdf_sections.page.description', {}, 'Formato, orientação e margens') },
  { value: 'output', label: studioCopy('pdf_sections.output.label', {}, 'Saída'), description: studioCopy('pdf_sections.output.description', {}, 'Renderizador e validação final') },
]

const studioStatusOptions = [
  { value: 'draft', label: studioCopy('status.draft.label', {}, 'Rascunho'), description: studioCopy('status.draft.description', {}, 'Ainda em construção e indisponível como modelo activo.') },
  { value: 'active', label: studioCopy('status.active.label', {}, 'Activo'), description: studioCopy('status.active.description', {}, 'Disponível para gerar novos documentos deste tipo.') },
  { value: 'archived', label: studioCopy('status.archived.label', {}, 'Arquivado'), description: studioCopy('status.archived.description', {}, 'Preservado para histórico, sem utilização em novos documentos.') },
]

const editorInspectorModes = [
  { value: 'layout', label: studioCopy('inspector_modes.layout', {}, 'Layout') },
  { value: 'style', label: studioCopy('inspector_modes.style', {}, 'Estilo') },
  { value: 'content', label: studioCopy('inspector_modes.content', {}, 'Conteúdo') },
  { value: 'media', label: studioCopy('inspector_modes.media', {}, 'Multimédia') },
]

const studioLabels = computed(() => ({
  analysis: {
    singular: studioCopy('document_labels.analysis.singular', {}, 'relatório analítico'),
    plural: studioCopy('document_labels.analysis.plural', {}, 'relatórios analíticos'),
    badge: studioCopy('document_labels.analysis.badge', {}, 'Estúdio analítico multi-página'),
  },
  executive: {
    singular: studioCopy('document_labels.executive.singular', {}, 'relatório executivo'),
    plural: studioCopy('document_labels.executive.plural', {}, 'relatórios executivos'),
    badge: studioCopy('document_labels.executive.badge', {}, 'Estúdio executivo multi-página'),
  },
  export_certificate: {
    singular: studioCopy('document_labels.export_certificate.singular', {}, 'certificado de exportação'),
    plural: studioCopy('document_labels.export_certificate.plural', {}, 'certificados de exportação'),
    badge: studioCopy('document_labels.export_certificate.badge', {}, 'Estúdio de exportação multi-página'),
  },
  import_certificate: {
    singular: studioCopy('document_labels.import_certificate.singular', {}, 'certificado de importação'),
    plural: studioCopy('document_labels.import_certificate.plural', {}, 'certificados de importação'),
    badge: studioCopy('document_labels.import_certificate.badge', {}, 'Estúdio de importação multi-página'),
  },
  quote: {
    singular: studioCopy('document_labels.quote.singular', {}, 'proforma'),
    plural: studioCopy('document_labels.quote.plural', {}, 'proformas'),
    badge: studioCopy('document_labels.quote.badge', {}, 'Estúdio comercial multi-página'),
  },
  invoice: {
    singular: studioCopy('document_labels.invoice.singular', {}, 'factura'),
    plural: studioCopy('document_labels.invoice.plural', {}, 'facturas'),
    badge: studioCopy('document_labels.invoice.badge', {}, 'Estúdio fiscal multi-página'),
  },
  receipt: {
    singular: studioCopy('document_labels.receipt.singular', {}, 'recibo'),
    plural: studioCopy('document_labels.receipt.plural', {}, 'recibos'),
    badge: studioCopy('document_labels.receipt.badge', {}, 'Estúdio de recibos multipágina'),
  },
  credit_note: {
    singular: studioCopy('document_labels.credit_note.singular', {}, 'nota de crédito'),
    plural: studioCopy('document_labels.credit_note.plural', {}, 'notas de crédito'),
    badge: studioCopy('document_labels.credit_note.badge', {}, 'Estúdio de rectificação multi-página'),
  },
  custom: {
    singular: studioCopy('document_labels.custom.singular', {}, 'documento'),
    plural: studioCopy('document_labels.custom.plural', {}, 'documentos'),
    badge: studioCopy('document_labels.custom.badge', {}, 'Documento livre com campos próprios'),
  },
  proposal: {
    singular: studioCopy('document_labels.proposal.singular', {}, 'proposta'),
    plural: studioCopy('document_labels.proposal.plural', {}, 'propostas'),
    badge: studioCopy('document_labels.proposal.badge', {}, 'Estúdio interno multi-página'),
  },
}[props.form.studio_type] || {
  singular: studioCopy('document_labels.default.singular', {}, 'documento'),
  plural: studioCopy('document_labels.default.plural', {}, 'documentos'),
  badge: studioCopy('document_labels.default.badge', {}, 'Estúdio multi-página'),
}))

function studioTypeLabel(type) {
  return {
    analysis: studioCopy('document_types.analysis', {}, 'Relatório analítico'),
    executive: studioCopy('document_types.executive', {}, 'Relatório executivo'),
    proposal: studioCopy('document_types.proposal', {}, 'Proposta'),
    export_certificate: studioCopy('document_types.export_certificate', {}, 'Certificado de exportação'),
    import_certificate: studioCopy('document_types.import_certificate', {}, 'Certificado de importação'),
    quote: studioCopy('document_types.quote', {}, 'Proforma'),
    invoice: studioCopy('document_types.invoice', {}, 'Factura'),
    receipt: studioCopy('document_types.receipt', {}, 'Recibo'),
    credit_note: studioCopy('document_types.credit_note', {}, 'Nota de crédito'),
    custom: studioCopy('document_types.custom', {}, 'Documento livre'),
  }[type] || studioCopy('document_types.default', {}, 'Documento')
}

const snippetTargetOptions = [
  { value: 'content', label: studioCopy('surfaces.content', {}, 'Corpo do documento') },
  { value: 'first_page_header_html', label: studioCopy('surfaces.first_page_header_html', {}, 'Cabeçalho da primeira página') },
  { value: 'default_header_html', label: studioCopy('surfaces.default_header_html', {}, 'Cabeçalho padrão') },
  { value: 'footer_html', label: studioCopy('surfaces.footer_html', {}, 'Rodapé') },
  { value: 'styles_css', label: studioCopy('surfaces.styles_css', {}, 'CSS adicional') },
]

const backgroundRepeatOptions = [
  { value: 'no-repeat', label: studioCopy('media_repeat.no_repeat', {}, 'Sem repetição') },
  { value: 'repeat-x', label: studioCopy('media_repeat.repeat_x', {}, 'Repetir horizontalmente') },
  { value: 'repeat-y', label: studioCopy('media_repeat.repeat_y', {}, 'Repetir verticalmente') },
  { value: 'repeat', label: studioCopy('media_repeat.repeat', {}, 'Repetir em mosaico') },
]

const themePresetOptions = [
  { value: 'corporate', label: studioCopy('themes.corporate', {}, 'Corporativo premium') },
  { value: 'compliance', label: studioCopy('themes.compliance', {}, 'Conformidade / ISO') },
  { value: 'field', label: studioCopy('themes.field', {}, 'Recolha e operações') },
  { value: 'minimal', label: studioCopy('themes.minimal', {}, 'Editorial minimalista') },
]

const studioFontOptions = [
  { value: 'Manrope, DejaVu Sans, sans-serif', label: studioCopy('fonts.brand.label', {}, 'Marca LIMS / Manrope'), description: studioCopy('fonts.brand.description', {}, 'A fonte principal da aplicação, limpa e séria para documentos premium.') },
  { value: 'Century Gothic, CenturyGothic, AppleGothic, DejaVu Sans, sans-serif', label: studioCopy('fonts.century_gothic.label', {}, 'Century Gothic'), description: studioCopy('fonts.century_gothic.description', {}, 'Geometria limpa para relatórios, propostas e capas com presença editorial.') },
  { value: 'DejaVu Sans, sans-serif', label: studioCopy('fonts.pdf_safe.label', {}, 'PDF seguro / DejaVu Sans'), description: studioCopy('fonts.pdf_safe.description', {}, 'Fallback mais compatível com mPDF e servidores sem fontes instaladas.') },
  { value: 'Georgia, serif', label: studioCopy('fonts.editorial_serif.label', {}, 'Editorial serifado'), description: studioCopy('fonts.editorial_serif.description', {}, 'Bom para capas institucionais e documentos mais formais.') },
  { value: 'Arial, sans-serif', label: studioCopy('fonts.universal.label', {}, 'Compatibilidade universal'), description: studioCopy('fonts.universal.description', {}, 'Opção conservadora para ambientes PDF antigos.') },
]

const pageFormatOptions = [
  { value: 'A4', label: 'A4', description: studioCopy('page_formats.a4.description', {}, 'Relatórios técnicos, certificados e propostas padrão.'), dimensions: pageSizeCatalog.A4 },
  { value: 'Letter', label: 'Letter', description: studioCopy('page_formats.letter.description', {}, 'Clientes internacionais que exigem papel norte-americano.'), dimensions: pageSizeCatalog.Letter },
  { value: 'Legal', label: 'Legal', description: studioCopy('page_formats.legal.description', {}, 'Contratos, anexos e propostas comerciais mais longas.'), dimensions: pageSizeCatalog.Legal },
  { value: 'custom', label: studioCopy('page_formats.custom.label', {}, 'Personalizado'), description: studioCopy('page_formats.custom.description', {}, 'Etiquetas, formatos especiais e documentos com medidas próprias.'), dimensions: null },
]

const orientationOptions = [
  { value: 'P', label: studioCopy('orientation.portrait', {}, 'Vertical') },
  { value: 'L', label: studioCopy('orientation.landscape', {}, 'Horizontal') },
]

const marginProfileOptions = [
  {
    key: 'controlled',
    label: studioCopy('margin_profiles.controlled.label', {}, 'Controlado'),
    description: studioCopy('margin_profiles.controlled.description', {}, 'Cabeçalho forte, rodapé com paginação e corpo técnico confortável.'),
    values: { margin_top: 20, margin_right: 14, margin_bottom: 22, margin_left: 14, first_page_margin_top: 56 },
  },
  {
    key: 'executive',
    label: studioCopy('margin_profiles.executive.label', {}, 'Executivo'),
    description: studioCopy('margin_profiles.executive.description', {}, 'Mais respiro para capas, destaques, assinaturas e documentos comerciais.'),
    values: { margin_top: 24, margin_right: 18, margin_bottom: 24, margin_left: 18, first_page_margin_top: 64 },
  },
  {
    key: 'technical-dense',
    label: studioCopy('margin_profiles.technical_dense.label', {}, 'Técnico denso'),
    description: studioCopy('margin_profiles.technical_dense.description', {}, 'Mais área útil para tabelas longas sem eliminar protecção de página.'),
    values: { margin_top: 16, margin_right: 10, margin_bottom: 18, margin_left: 10, first_page_margin_top: 44 },
  },
  {
    key: 'full-bleed',
    label: studioCopy('margin_profiles.full_bleed.label', {}, 'Capa / fundo total'),
    description: studioCopy('margin_profiles.full_bleed.description', {}, 'Margens mínimas para páginas com fundo visual ou capa editorial.'),
    values: { margin_top: 8, margin_right: 8, margin_bottom: 10, margin_left: 8, first_page_margin_top: 12 },
  },
]

const rendererOptions = computed(() => [
  {
    value: 'internal',
    label: studioCopy('renderers.internal.label', {}, 'mPDF interno'),
    badge: 'CSS 2.1',
    available: true,
    description: studioCopy('renderers.internal.description', {}, 'Seguro para documentos clássicos, cabeçalhos, rodapés e tabelas. Não é 1:1 com o navegador quando usa grid, flex avançado, filtros, transformações, sombras complexas ou CSS moderno.'),
  },
  {
    value: 'chrome',
    label: studioCopy('renderers.chrome.label', {}, 'Spatie Laravel PDF · Chrome'),
    badge: props.rendererCapabilities?.chrome?.available ? studioCopy('renderers.badges.available', {}, 'Disponível') : studioCopy('renderers.badges.check_server', {}, 'Verificar servidor'),
    available: Boolean(props.rendererCapabilities?.chrome?.available),
    description: props.rendererCapabilities?.chrome?.description || studioCopy('renderers.chrome.description', {}, 'Renderização Chromium para maior fidelidade à área de desenho. Requer chrome-php/chrome e Chrome/Chromium no servidor.'),
    binaryPath: props.rendererCapabilities?.chrome?.binary_path || '',
    binaryConfigured: Boolean(props.rendererCapabilities?.chrome?.binary_configured),
    binaryExecutable: Boolean(props.rendererCapabilities?.chrome?.binary_executable),
  },
  {
    value: 'browsershot',
    label: studioCopy('renderers.browsershot.label', {}, 'Spatie Laravel PDF · Browsershot'),
    badge: props.rendererCapabilities?.browsershot?.available ? studioCopy('renderers.badges.available', {}, 'Disponível') : studioCopy('renderers.badges.requires_driver', {}, 'Requer motor'),
    available: Boolean(props.rendererCapabilities?.browsershot?.available),
    description: props.rendererCapabilities?.browsershot?.description || studioCopy('renderers.browsershot.description', {}, 'Renderização Chromium via Puppeteer/Browsershot. Requer spatie/browsershot, Node e Chrome/Chromium no servidor.'),
  },
  {
    value: 'canva',
    label: studioCopy('renderers.canva.label', {}, 'Ligado ao Canva'),
    badge: studioCopy('renderers.badges.reference', {}, 'Referência'),
    available: true,
    description: studioCopy('renderers.canva.description', {}, 'Mantém uma referência externa de design. Não substitui a geração PDF interna do estúdio.'),
  },
])

const selectedRendererOption = computed(() => rendererOptions.value.find((option) => option.value === props.form.renderer) || rendererOptions.value[0])
const rendererSelectionUnavailable = computed(() => selectedRendererOption.value && !selectedRendererOption.value.available)

const tableStylePresets = [
  {
    key: 'iso-controlled',
    label: studioCopy('table_presets.iso_controlled.label', {}, 'ISO controlado'),
    description: studioCopy('table_presets.iso_controlled.description', {}, 'Cabeçalho institucional, contraste alto e bordas sóbrias para relatórios técnicos.'),
    values: {
      table_header_background: '#143d37',
      table_header_text_color: '#fffaf0',
      table_border_color: '#ded3bf',
      table_font_size: 10,
      table_cell_padding: 8,
      table_summary_background: '#fffdf7',
      table_summary_text_color: '#15231f',
      table_summary_muted_color: '#64748b',
    },
  },
  {
    key: 'analysis-bilingual',
    label: studioCopy('table_presets.analysis_bilingual.label', {}, 'Análise bilingue'),
    description: studioCopy('table_presets.analysis_bilingual.description', {}, 'Densidade adequada para tabelas com título em português e legenda técnica em inglês.'),
    values: {
      table_header_background: '#0f4a44',
      table_header_text_color: '#f8f4ea',
      table_border_color: '#b8d7d1',
      table_font_size: 9,
      table_cell_padding: 7,
      table_summary_background: '#f6fbf8',
      table_summary_text_color: '#123b35',
      table_summary_muted_color: '#54736b',
    },
  },
  {
    key: 'commercial-clean',
    label: studioCopy('table_presets.commercial_clean.label', {}, 'Comercial limpo'),
    description: studioCopy('table_presets.commercial_clean.description', {}, 'Mais respiro para propostas, facturas e documentos que precisam de leitura executiva.'),
    values: {
      table_header_background: '#241c15',
      table_header_text_color: '#fffaf0',
      table_border_color: '#e6dccb',
      table_font_size: 10,
      table_cell_padding: 10,
      table_summary_background: '#fffaf0',
      table_summary_text_color: '#241c15',
      table_summary_muted_color: '#7a6a56',
    },
  },
  {
    key: 'traceability-compact',
    label: studioCopy('table_presets.traceability_compact.label', {}, 'Rastreio compacto'),
    description: studioCopy('table_presets.traceability_compact.description', {}, 'Linhas mais densas para anexos, cadeias de custódia e listas longas sem perder legibilidade.'),
    values: {
      table_header_background: '#1f2937',
      table_header_text_color: '#ffffff',
      table_border_color: '#cbd5e1',
      table_font_size: 8,
      table_cell_padding: 5,
      table_summary_background: '#f8fafc',
      table_summary_text_color: '#1f2937',
      table_summary_muted_color: '#64748b',
    },
  },
]

const themeCatalog = {
  corporate: {
    accent: 'bg-[var(--ink)]',
    badge: 'Operacional',
    description: 'Visual executivo com capa forte, contraste alto e tabelas comerciais mais sóbrias.',
    styles: [
      'body{font-family:Manrope,DejaVu Sans,sans-serif;color:#15231f;font-size:11px;line-height:1.6;}',
      'h1{font-size:28px;line-height:1.15;color:#15231f;margin:0 0 18px;font-weight:700;}',
      'h2{font-size:16px;color:#15231f;margin:24px 0 10px;font-weight:700;}',
      'p{margin:0 0 10px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th{background:#143d37;color:#fffaf0;font-size:10px;letter-spacing:0.04em;text-transform:uppercase;}',
      'th,td{border:1px solid #ded3bf;padding:8px;vertical-align:top;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid #143d37;padding-bottom:12px;"><div><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#6b7b74;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;color:#15231f;">{{document_code}}</h2></div><div style="text-align:right;font-size:10px;color:#6b7b74;"><div>{{customer_name}}</div><div>{{issue_date}}</div></div></div>',
    defaultHeaderHtml: '<div style="display:flex;justify-content:space-between;font-size:10px;color:#475a53;"><span>{{document_code}}</span><span>{{customer_name}}</span></div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#475a53;border-top:1px solid #ded3bf;padding-top:6px;"><span>Documento controlado</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
  compliance: {
    accent: 'bg-[var(--success)]',
    badge: 'ISO 17025',
    description: 'Ênfase na decisão, rastreabilidade, incerteza e linguagem mais regulatória.',
    styles: [
      'body{font-family:Manrope,DejaVu Sans,sans-serif;color:#052e16;font-size:11px;line-height:1.65;}',
      'h1{font-size:26px;color:#14532d;margin:0 0 18px;font-weight:700;}',
      'h2{font-size:15px;color:#14532d;margin:22px 0 10px;font-weight:700;}',
      'p{margin:0 0 10px;}',
      'ul{padding-left:18px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th{background:#14532d;color:#ffffff;font-size:10px;letter-spacing:0.05em;text-transform:uppercase;}',
      'th,td{border:1px solid #bbf7d0;padding:8px;vertical-align:top;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="border-bottom:2px solid #14532d;padding-bottom:12px;"><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#166534;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;color:#14532d;">{{document_code}}</h2><p style="margin:8px 0 0;font-size:10px;color:#166534;">Decisão, conformidade e rastreabilidade documental</p></div>',
    defaultHeaderHtml: '<div style="display:flex;justify-content:space-between;font-size:10px;color:#166534;"><span>{{document_code}}</span><span>{{customer_name}}</span></div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#166534;border-top:1px solid #86efac;padding-top:6px;"><span>Regra de decisão e rastreabilidade</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
  field: {
    accent: 'bg-[var(--critical)]',
    badge: 'Campo e logística',
    description: 'Melhor para recolha, cadeia de custódia, recepção e operação fora do laboratório.',
    styles: [
      'body{font-family:Manrope,DejaVu Sans,sans-serif;color:#7c2d12;font-size:11px;line-height:1.65;}',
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
      'body{font-family:Manrope,DejaVu Sans,sans-serif;color:#15231f;font-size:11px;line-height:1.7;}',
      'h1{font-size:30px;color:#15231f;margin:0 0 22px;font-weight:600;}',
      'h2{font-size:15px;color:#15231f;margin:24px 0 10px;font-weight:600;}',
      'p{margin:0 0 10px;}',
      'table{width:100%;border-collapse:collapse;}',
      'th,td{border-bottom:1px solid #ded3bf;padding:8px 4px;vertical-align:top;}',
      'th{font-size:10px;color:#6b7b74;letter-spacing:0.06em;text-transform:uppercase;}',
    ].join(''),
    firstPageHeaderHtml: '<div style="padding-bottom:12px;border-bottom:1px solid #ded3bf;"><div style="font-size:10px;letter-spacing:0.18em;text-transform:uppercase;color:#6b7b74;">{{lab_name}}</div><h2 style="margin:10px 0 0;font-size:18px;color:#15231f;">{{document_code}}</h2></div>',
    defaultHeaderHtml: '<div style="font-size:10px;color:#6b7b74;">{{document_code}} · {{customer_name}}</div>',
    footerHtml: '<div style="display:flex;justify-content:space-between;font-size:9px;color:#6b7b74;border-top:1px solid #ded3bf;padding-top:6px;"><span>Documento controlado</span><span>Página {PAGENO}/{nbpg}</span></div>',
  },
}

const placeholderLabels = {
  '{document_code}': 'Código do documento',
  '{{document_code}}': 'Código do documento',
  '{certificate_number}': 'Número do certificado',
  '{proposal_number}': 'Número da proposta',
  '{document_number}': 'Número do documento',
  '{report_title}': 'Título do relatório',
  '{period_label}': 'Período analisado',
  '{issue_date}': 'Data de emissão',
  '{{issue_date}}': 'Data de emissão',
  '{customer_name}': 'Cliente',
  '{{customer_name}}': 'Cliente',
  '{lab_name}': 'Laboratório',
  '{{lab_name}}': 'Laboratório',
  '{lab_details}': 'Dados do laboratório',
  '{customer_details}': 'Dados do cliente',
  '{document_keywords}': 'Palavras-chave do documento',
  '{certificate_code}': 'Código do certificado',
  '{warehouse_name}': 'Armazém',
  '{service_location}': 'Local do serviço',
  '{sample_entry_code}': 'Código de entrada da amostra',
  '{sample_code}': 'Código da amostra',
  '{sample_name}': 'Nome da amostra',
  '{sample_type}': 'Tipo de amostra',
  '{sample_product}': 'Produto da amostra',
  '{sample_matrix}': 'Matriz da amostra',
  '{sample_lot}': 'Lote da amostra',
  '{sample_origin}': 'Origem da amostra',
  '{sampling_plan_ref}': 'Plano de amostragem',
  '{collection_date}': 'Data de recolha',
  '{received_at}': 'Data de recepção',
  '{sample_details}': 'Detalhes da amostra',
  '{collection_details}': 'Recepção e cadeia de custódia',
  '{analytical_scope}': 'Âmbito analítico',
  '{validated_by}': 'Responsável pela validação',
  '{conclusion}': 'Conclusão técnica',
  '{executive_summary}': 'Resumo executivo',
  '{executive_kpis}': 'Indicadores executivos',
  '{executive_charts}': 'Gráficos executivos',
  '{executive_chart_title}': 'Título do gráfico executivo',
  '{executive_chart_labels}': 'Etiquetas do gráfico executivo',
  '{executive_chart_values}': 'Valores do gráfico executivo',
  '{executive_chart_caption}': 'Legenda do gráfico executivo',
  '{top_customers_table}': 'Clientes com maior actividade',
  '{quote_number}': 'Número da proforma',
  '{expiry_date}': 'Data de validade',
  '{due_date}': 'Data de vencimento',
  '{payment_type}': 'Forma de pagamento',
  '{reason_label}': 'Motivo da rectificação',
  '{items_table}': 'Tabela de itens',
  '{summary_table}': 'Resumo financeiro',
  '{results_table}': 'Tabela de resultados',
  '{analysis_chart_title}': 'Título do gráfico de resultados',
  '{analysis_chart_labels}': 'Etiquetas do gráfico de resultados',
  '{analysis_chart_values}': 'Valores do gráfico de resultados',
  '{analysis_chart_caption}': 'Legenda do gráfico de resultados',
  '{analysis_chart_card}': 'Cartão visual dos resultados',
  '{decision_rule}': 'Regra de decisão',
  '{uncertainty_statement}': 'Declaração de incerteza',
  '{signature_block}': 'Bloco de assinatura',
  '{banking_details}': 'Dados bancários',
  '{bank_name}': 'Banco',
  '{bank_account_name}': 'Titular da conta',
  '{bank_account_number}': 'Número da conta',
  '{bank_iban}': 'IBAN',
  '{bank_swift}': 'SWIFT/BIC',
  '{bank_details}': 'Observações bancárias',
  '{verification_url}': 'Ligação de verificação',
  '{proposal_authenticity}': 'QR e autenticidade da proposta',
  '{proposal_acceptance_evidence}': 'Evidência de aceite da proposta',
  '{observations}': 'Observações',
  '{exporter_name}': 'Exportador',
  '{importer_name}': 'Importador',
  '{origin_country}': 'País de origem',
  '{destination_country}': 'País de destino',
  '{origin_city}': 'Cidade de origem',
  '{destination_city}': 'Cidade de destino',
  '{transport_type}': 'Tipo de transporte',
  '{authorized_personnel}': 'Responsável autorizado',
  '{expedition_date}': 'Data de expedição',
  '{expedition_location}': 'Local de expedição',
  '{port_entry}': 'Porto de entrada',
  '{port_exit}': 'Porto de saída',
  '{products_table}': 'Tabela de produtos',
  '{remarks}': 'Observações do certificado',
}

function placeholderLabelFor(placeholder, fallbackLabel = '') {
  return fallbackLabel
    || placeholderLabels[placeholder]
    || String(placeholder).replace(/[{}]/g, '').replaceAll('_', ' ')
}

const translatedPlaceholders = computed(() => {
  const entries = []
  const seen = new Set()
  const addPlaceholder = (value, label = '') => {
    const placeholder = String(value || '').trim()

    if (!placeholder || seen.has(placeholder)) {
      return
    }

    seen.add(placeholder)
    entries.push({
      value: placeholder,
      label: placeholderLabelFor(placeholder, label),
    })
  }

  if (Array.isArray(props.layoutSchema.variable_catalog)) {
    props.layoutSchema.variable_catalog.forEach((item) => {
      if (typeof item === 'string') {
        addPlaceholder(item)

        return
      }

      addPlaceholder(item?.value, item?.label)
    })
  }

  if (isCustomDocument.value) {
    customFields.value.filter((field) => fieldKeyPattern.test(field?.key || ''))
      .forEach((field) => addPlaceholder(`{${field.key}}`, field.label || field.key))
  }

  props.placeholders.forEach((placeholder) => addPlaceholder(placeholder))

  return entries
})

watch(() => props.exportSettings.paper_size, (paperSize) => {
  if (paperSize === 'custom') {
    ensureCustomPageDefaults()
  }
})

const documentFontFamily = computed(() => props.layoutSchema.document_font_family || 'Manrope, DejaVu Sans, sans-serif')

function syncAdvancedCompositionState(event) {
  advancedCompositionOpen.value = Boolean(event?.target?.open)
}

const mediaPickerTargetLabel = computed(() => {
  if (media.target.scope === 'document-background') {
    return studioCopy('media_picker.target.document_background')
  }

  if (media.target.scope === 'asset-url') {
    return studioCopy('media_picker.target.asset_url')
  }

  if (media.target.scope === 'new-canvas-block') {
    return studioCopy('media_picker.target.new_canvas_block', {
      type: blockKindLabel(media.target.blockKind || 'image'),
    })
  }

  if (media.target.scope === 'selected-block') {
    return studioCopy('media_picker.target.selected_block', {
      field: mediaFieldLabel(media.target.field),
    })
  }

  return studioCopy('media_picker.target.selected')
})

const selectedThemePreset = computed(() => {
  return themeCatalog[props.form.theme_preset] ?? themeCatalog.corporate
})

const {
  view, canvasBlocks, selectedCanvasBlockId, selectedCanvasBlock, normalizeCanvasBlockPlacements, canvas,
  visibleCanvasBlocks,
} = useStudioBlocks({
  schema: () => props.layoutSchema, target: snippetTarget, page: () => currentPreviewSegment.value,
  surfaces: canvasSurfaceOptions, report: true,
})

const selectedCanvasBlockKindLabel = computed(() => {
  if (!selectedCanvasBlock.value) {
    return 'Bloco'
  }

  return blockKindLabel(selectedCanvasBlock.value.block_kind)
})

const previewThemeColorReplacements = computed(() => studioThemeColorReplacements(page.props?.settings || {}))

const previewReplacementMap = computed(() => ({
  '{document_code}': 'DOC-2026-001',
  '{issue_date}': '04/05/2026',
  '{lab_name}': 'Laboratório Central',
  '{customer_name}': 'Cliente industrial de referência',
  ...props.previewReplacements,
  ...previewThemeColorReplacements.value,
}))

const paginationPlaceholderKeys = new Set(['PAGENO', 'nbpg'])

const normalisedPreviewReplacements = computed(() => {
  return normalizeStudioPreviewReplacements(previewReplacementMap.value)
})

function interpolatePreviewHtml(html, scopedReplacements = {}) {
  return interpolateStudioPreviewHtml(html, {
    ...normalisedPreviewReplacements.value,
    ...scopedReplacements,
  })
}

const layerOptions = computed(() => ({
  canvas, content: block => studioBlockContent(block, interpolatePreviewHtml, canvas.report), interpolate: interpolatePreviewHtml,
  shadow: canvasBlockShadow,
  grid: view.value.snap_to_grid ? view.value.snap_grid_size : 0,
  disabled: Boolean(media.target || media.busy || pendingPreset.value),
}))

const previewSegments = computed(() => canvas.pages(interpolatePreviewHtml(props.layoutSchema.body_html || ''),
  block => inlineStudioBlock(block, layerOptions.value)))

const { previewPages, currentPreviewPage, currentPreviewSegment, visiblePreviewPages, recordFlowBreaks, editorCanvasPage } =
  useStudioPages(previewSegments, activePreviewPage, previewDisplayMode)

const previewPageStyle = computed(() => {
  const image = safePreviewCssUrl(props.layoutSchema.background_image_path)
  const backgroundColor = safeCssColorValue(props.layoutSchema.page_background_color, '#fffdf7')
  const style = { backgroundColor }

  if (!image) {
    return style
  }

  return {
    ...style,
    backgroundImage: image,
    backgroundSize: safeCssImageFitValue(props.layoutSchema.background_size, 'cover'),
    backgroundPosition: safeCssPositionValue(props.layoutSchema.background_position, 'center center'),
    backgroundRepeat: safeCssRepeatValue(props.layoutSchema.background_repeat, 'no-repeat'),
  }
})

const previewPageDimensions = computed(() => studioPageDimensions(props.exportSettings))
const paperOptions = computed(() => ({
  layers: layerOptions.value, total: previewPages.value.length || 1,
  dimensions: previewPageDimensions.value, pageStyle: previewPageFrameStyle.value,
  margin: previewMarginStyleForPage, header: previewHeaderHtmlForPage, footer: previewFooterHtmlForPage,
  grid: view.value.show_canvas_grid ? view.value.snap_grid_size : 0, safeArea: view.value.page_safe_area,
}))
const previewPageFormatLabel = computed(() => studioPageFormatLabel(props.exportSettings))

const previewPageFrameStyle = computed(() => ({ ...previewPageStyle.value, ...previewStyleVariables.value }))

function stripHtml(value) {
  return String(value || '')
    .replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, ' ')
    .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;/gi, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

function blockQualityFields(block) {
  const fields = [
    'content_html',
    'image_url',
    'background_image',
    'signature_label',
    'signature_name',
    'signature_title',
    'signature_date_label',
    'qr_content',
    'qr_label',
    'chart_title',
    'chart_caption',
    'chart_svg',
    'chart_image_url',
  ]

  return fields
    .filter((field) => block[field])
    .map((field) => ({
      label: `${block.title || blockKindLabel(block.block_kind)} · ${field.replaceAll('_', ' ')}`,
      pane: 'compose',
      value: block[field],
    }))
}

const studioSurfaceSources = computed(() => {
  const sources = [
    { label: studioCopy('surfaces.content', {}, 'Corpo do documento'), pane: 'compose', value: props.layoutSchema.body_html || '' },
    { label: studioCopy('surfaces.first_page_header_html', {}, 'Cabeçalho da primeira página'), pane: 'pdf', value: props.layoutSchema.first_page_header_html || '' },
    { label: studioCopy('surfaces.default_header_html', {}, 'Cabeçalho padrão'), pane: 'pdf', value: props.layoutSchema.default_header_html || '' },
    { label: studioCopy('surfaces.footer_html', {}, 'Rodapé'), pane: 'pdf', value: props.layoutSchema.footer_html || '' },
    { label: studioCopy('surfaces.styles_css', {}, 'CSS adicional'), pane: 'pdf', value: props.layoutSchema.styles_css || '' },
    { label: studioCopy('surfaces.document_background', {}, 'Fundo do documento'), pane: 'pdf', value: props.layoutSchema.background_image_path || '' },
  ]

  canvasBlocks.value.forEach((block) => {
    sources.push(...blockQualityFields(block))
  })

  return sources
})

const unresolvedPlaceholders = computed(() => {
  const replacements = normalisedPreviewReplacements.value
  const unresolved = new Map()

  studioSurfaceSources.value.forEach((source) => {
    const matches = String(source.value || '').match(studioPlaceholderTokenPattern) || []

    matches.forEach((token) => {
      const key = normaliseStudioPreviewPlaceholderToken(token)

      if (!key || paginationPlaceholderKeys.has(key) || isStudioConditionalPlaceholderKey(key) || Object.prototype.hasOwnProperty.call(replacements, key)) {
        return
      }

      if (!unresolved.has(key)) {
        unresolved.set(key, {
          key,
          token,
          label: token,
          source: source.label,
          pane: source.pane,
        })
      }
    })
  })

  return Array.from(unresolved.values())
})

const rendererCssRiskCatalog = [
  { key: 'grid', label: 'CSS Grid', pattern: /display\s*:\s*grid/i },
  { key: 'flex', label: studioCopy('css_risks.flex', {}, 'Flexbox avançado'), pattern: /display\s*:\s*(inline-)?flex/i },
  { key: 'filter', label: studioCopy('css_risks.filter', {}, 'Filtros visuais'), pattern: /\b(backdrop-)?filter\s*:/i },
  { key: 'transform', label: studioCopy('css_risks.transform', {}, 'Transformações'), pattern: /\btransform\s*:/i },
  { key: 'sticky', label: studioCopy('css_risks.sticky', {}, 'Posicionamento sticky'), pattern: /position\s*:\s*sticky/i },
  { key: 'gradient', label: studioCopy('css_risks.gradient', {}, 'Gradientes complexos'), pattern: /(linear|radial)-gradient\(/i },
  { key: 'shadow', label: studioCopy('css_risks.shadow', {}, 'Sombras CSS'), pattern: /\bbox-shadow\s*:/i },
]

const canvasRendererRiskSource = computed(() => {
  return visibleCanvasBlocks.value
    .map((block) => {
      const riskTokens = []

      if (Math.abs(Number(block.rotation_deg || 0)) > 0) {
        riskTokens.push('transform: rotate();')
      }

      if ((block.shadow_preset || 'soft') !== 'none') {
        riskTokens.push('box-shadow: canvas-shadow;')
      }

      if (String(block.background_color || '').includes('gradient(') || String(block.overlay_color || '').includes('gradient(')) {
        riskTokens.push('linear-gradient();')
      }

      return riskTokens.join('\n')
    })
    .filter(Boolean)
    .join('\n')
})

const rendererCssRisks = computed(() => {
  if (props.form.renderer !== 'internal') {
    return []
  }

  const documentSource = studioSurfaceSources.value
    .map((source) => source.value)
    .concat(canvasRendererRiskSource.value)
    .join('\n')

  return rendererCssRiskCatalog.filter((risk) => risk.pattern.test(documentSource))
})

const documentHasBodyContent = computed(() => {
  return stripHtml(props.layoutSchema.body_html).length > 0
    || visibleCanvasBlocks.value.some((block) => block.surface === 'content')
})

const documentHasHeader = computed(() => {
  return stripHtml(props.layoutSchema.first_page_header_html).length > 0
    || stripHtml(props.layoutSchema.default_header_html).length > 0
    || visibleCanvasBlocks.value.some((block) => ['first_page_header_html', 'default_header_html'].includes(block.surface))
})

const documentHasFooter = computed(() => {
  return stripHtml(props.layoutSchema.footer_html).length > 0
    || visibleCanvasBlocks.value.some((block) => block.surface === 'footer_html')
})

const pdfSurfaceCards = computed(() => [
  {
    surface: 'first_page_header_html',
    label: studioCopy('pdf_surface_cards.first_page_header.label', {}, 'Abertura da primeira página'),
    description: studioCopy('pdf_surface_cards.first_page_header.description', {}, 'Identidade, título e contexto documental para a página de entrada.'),
    pageNumber: 1,
  },
  {
    surface: 'default_header_html',
    label: studioCopy('pdf_surface_cards.default_header.label', {}, 'Cabeçalho das páginas seguintes'),
    description: studioCopy('pdf_surface_cards.default_header.description', {}, 'Referência compacta que acompanha documentos multi-página.'),
    pageNumber: Math.min(2, Math.max(previewPages.value.length, 1)),
  },
  {
    surface: 'footer_html',
    label: studioCopy('pdf_surface_cards.footer.label', {}, 'Rodapé e paginação'),
    description: studioCopy('pdf_surface_cards.footer.description', {}, 'Controlo documental, autenticação, versão e número de página.'),
    pageNumber: 1,
  },
].map((card) => {
  const objectCount = visibleCanvasBlocks.value.filter((block) => block.surface === card.surface).length
  const hasHtml = stripHtml(props.layoutSchema[card.surface] || '').length > 0

  return {
    ...card,
    objectCount,
    isConfigured: hasHtml || objectCount > 0,
  }
}))

const configuredPdfSurfaceCount = computed(() => {
  return pdfSurfaceCards.value.filter((surface) => surface.isConfigured).length
})

const documentHasSignature = computed(() => {
  return String(props.layoutSchema.body_html || '').includes('{signature_block}')
    || String(props.layoutSchema.body_html || '').includes('{{signature_block}}')
    || visibleCanvasBlocks.value.some((block) => block.block_kind === 'signature')
})

const documentBenefitsFromSignature = computed(() => {
  return ['analysis', 'export_certificate', 'import_certificate', 'quote', 'invoice', 'receipt', 'credit_note', 'proposal', 'custom'].includes(props.form.studio_type)
})

const studioQualityIssues = computed(() => {
  const issues = []

  if (!documentHasBodyContent.value) {
    issues.push({
      key: 'empty-body',
      tone: 'critical',
      title: studioCopy('quality.issues.empty_body.title', {}, 'Documento sem corpo útil'),
      description: studioCopy('quality.issues.empty_body.description', {}, 'Adicione texto, tabelas ou blocos ao corpo antes de exportar.'),
      pane: 'compose',
    })
  }

  if (unresolvedPlaceholders.value.length) {
    const preview = unresolvedPlaceholders.value.slice(0, 3).map((placeholder) => placeholder.label).join(', ')

    issues.push({
      key: 'unresolved-placeholders',
      tone: 'critical',
      title: studioCopy('quality.issues.unresolved_placeholders.title', {
        count: unresolvedPlaceholders.value.length,
      }, `${unresolvedPlaceholders.value.length} variável${unresolvedPlaceholders.value.length === 1 ? '' : 's'} sem dados de pré-visualização`),
      description: studioCopy('quality.issues.unresolved_placeholders.description', {
        preview: `${preview}${unresolvedPlaceholders.value.length > 3 ? '…' : ''}`,
      }, `Revise ${preview}${unresolvedPlaceholders.value.length > 3 ? '…' : ''} para evitar PDF com texto cru.`),
      pane: unresolvedPlaceholders.value[0]?.pane || 'compose',
    })
  }

  if (rendererCssRisks.value.length) {
    issues.push({
      key: 'renderer-risk',
      tone: 'warning',
      title: studioCopy('quality.issues.renderer_risk.title', {}, 'mPDF pode não reproduzir o design 1:1'),
      description: studioCopy('quality.issues.renderer_risk.description', {
        risks: rendererCssRisks.value.map((risk) => risk.label).slice(0, 3).join(', '),
      }, `${rendererCssRisks.value.map((risk) => risk.label).slice(0, 3).join(', ')} exigem Chrome PDF para fidelidade superior.`),
      pane: 'pdf',
      action: 'chrome',
    })
  }

  if (!documentHasHeader.value) {
    issues.push({
      key: 'missing-header',
      tone: 'warning',
      title: studioCopy('quality.issues.missing_header.title', {}, 'Cabeçalhos por página ainda vazios'),
      description: studioCopy('quality.issues.missing_header.description', {}, 'Configure cabeçalho da primeira página e cabeçalho padrão para documentos multi-página.'),
      pane: 'pdf',
    })
  }

  if (!documentHasFooter.value) {
    issues.push({
      key: 'missing-footer',
      tone: 'warning',
      title: studioCopy('quality.issues.missing_footer.title', {}, 'Rodapé ou paginação não configurados'),
      description: studioCopy('quality.issues.missing_footer.description', {}, 'Inclua paginação, código do documento ou trilha de emissão no rodapé.'),
      pane: 'pdf',
    })
  }

  if (documentBenefitsFromSignature.value && !documentHasSignature.value) {
    issues.push({
      key: 'missing-signature',
      tone: 'advisory',
      title: studioCopy('quality.issues.missing_signature.title', {}, 'Assinatura ainda não configurada'),
      description: studioCopy('quality.issues.missing_signature.description', {}, 'Adicione bloco de assinatura ou variável {signature_block} para emissão formal.'),
      pane: 'compose',
    })
  }

  return issues
})

const studioQualityStatus = computed(() => {
  const criticalCount = studioQualityIssues.value.filter((issue) => issue.tone === 'critical').length

  if (criticalCount > 0) {
    return {
      label: studioCopy('quality.status.requires_review.label', {}, 'Requer revisão'),
      description: studioCopy('quality.status.requires_review.description', {}, 'Há conteúdo que pode sair incompleto no PDF.'),
      class: 'border-rose-200 bg-rose-50 text-rose-950 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-100',
    }
  }

  if (studioQualityIssues.value.length) {
    return {
      label: studioCopy('quality.status.almost_ready.label', {}, 'Por rever'),
      description: studioCopy('quality.status.almost_ready.description', {}, 'Confira as recomendações antes de gerar o PDF.'),
      class: 'border-amber-200 bg-amber-50 text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100',
    }
  }

  return {
    label: studioCopy('quality.status.ready.label', {}, 'Pronto para PDF'),
    description: studioCopy('quality.status.ready.description', {}, 'Variáveis, estrutura e renderizador estão coerentes para exportação.'),
    class: 'border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100',
  }
})

const studioQualityMetrics = computed(() => [
  { label: studioCopy('quality.metrics.pages', {}, 'Páginas'), value: String(previewPages.value.length || 1) },
  { label: studioCopy('quality.metrics.open_variables', {}, 'Variáveis abertas'), value: String(unresolvedPlaceholders.value.length) },
  { label: studioCopy('quality.metrics.css_risks', {}, 'Riscos CSS'), value: String(rendererCssRisks.value.length) },
])

function focusQualityIssue(issue) {
  activeStudioPane.value = issue?.pane || 'compose'
}

function preferChromeRenderer() {
  if (props.rendererCapabilities?.chrome?.available) {
    props.form.renderer = 'chrome'
  }

  activeStudioPane.value = 'pdf'
}

function pdfSurfacePreviewHtml(surface) {
  return interpolatePreviewHtml(props.layoutSchema[surface] || '', {
    PAGENO: surface === 'default_header_html' ? '2' : '1',
    nbpg: String(Math.max(previewPages.value.length, 1)),
  })
}

function editPdfSurfaceInCanvas(surface, pageNumber = 1) {
  snippetTarget.value = surface
  activePreviewPage.value = clamp(pageNumber, 1, Math.max(previewPages.value.length, 1))
  previewMode.value = surface === 'default_header_html' ? 'following-page' : 'first-page'
  activeStudioPane.value = 'compose'
}

function previewMarginStyleForPage(pageNumber) {
  return studioPageMargins(props.exportSettings, pageNumber, { top: 20, bottom: 20 })
}

const previewPageSummary = computed(() => {
  const dimensions = previewPageDimensions.value
  const format = props.exportSettings.paper_size === 'custom'
    ? studioCopy('page_formats.custom.label', {}, 'Personalizado')
    : props.exportSettings.paper_size || 'A4'
  const orientation = props.exportSettings.orientation === 'L'
    ? studioCopy('orientation.landscape_lower', {}, 'horizontal')
    : studioCopy('orientation.portrait_lower', {}, 'vertical')

  return `${format} · ${Math.round(dimensions.width)} x ${Math.round(dimensions.height)} mm · ${orientation}`
})

const previewMarginSummary = computed(() => {
  const top = numericSetting(props.exportSettings.margin_top, 20)
  const right = numericSetting(props.exportSettings.margin_right, 14)
  const bottom = numericSetting(props.exportSettings.margin_bottom, 20)
  const left = numericSetting(props.exportSettings.margin_left, 14)
  const firstTop = numericSetting(props.exportSettings.first_page_margin_top, top)

  return studioCopy('page_summaries.margins', {
    top,
    right,
    bottom,
    left,
    firstTop,
  }, `Margens ${top}/${right}/${bottom}/${left} mm · primeira página ${firstTop} mm no topo`)
})

const selectedPageFormatOption = computed(() => {
  return pageFormatOptions.find((option) => option.value === props.exportSettings.paper_size) || pageFormatOptions[0]
})

const printableAreaDimensions = computed(() => {
  const dimensions = previewPageDimensions.value
  const top = numericSetting(props.exportSettings.margin_top, 20)
  const right = numericSetting(props.exportSettings.margin_right, 14)
  const bottom = numericSetting(props.exportSettings.margin_bottom, 22)
  const left = numericSetting(props.exportSettings.margin_left, 14)

  return {
    width: Math.max(0, dimensions.width - left - right),
    height: Math.max(0, dimensions.height - top - bottom),
  }
})

const printableAreaSummary = computed(() => {
  const area = printableAreaDimensions.value

  return studioCopy('page_summaries.printable_area', {
    width: Math.round(area.width),
    height: Math.round(area.height),
  }, `${Math.round(area.width)} x ${Math.round(area.height)} mm úteis`)
})

const activeMarginProfileKey = computed(() => {
  return marginProfileOptions.find((profile) => {
    return Object.entries(profile.values).every(([key, value]) => {
      return Number(props.exportSettings[key]) === Number(value)
    })
  })?.key || null
})

const exportSetupIssues = computed(() => {
  const issues = []
  const dimensions = previewPageDimensions.value
  const area = printableAreaDimensions.value
  const top = numericSetting(props.exportSettings.margin_top, 20)
  const bottom = numericSetting(props.exportSettings.margin_bottom, 22)
  const left = numericSetting(props.exportSettings.margin_left, 14)
  const right = numericSetting(props.exportSettings.margin_right, 14)
  const firstTop = numericSetting(props.exportSettings.first_page_margin_top, top)

  if (props.exportSettings.paper_size === 'custom') {
    const width = numericSetting(props.exportSettings.custom_page_width, 0)
    const height = numericSetting(props.exportSettings.custom_page_height, 0)

    if (width < 50 || height < 50) {
      issues.push({
        tone: 'critical',
        title: studioCopy('export_issues.custom_size.title', {}, 'Tamanho personalizado incompleto'),
        description: studioCopy('export_issues.custom_size.description', {}, 'Defina largura e altura reais em milímetros para o Chrome e o mPDF gerarem a mesma página.'),
      })
    }
  }

  if (left + right >= dimensions.width * 0.5) {
    issues.push({
      tone: 'critical',
      title: studioCopy('export_issues.side_margins.title', {}, 'Margens laterais excessivas'),
      description: studioCopy('export_issues.side_margins.description', {}, 'A largura útil está demasiado reduzida para tabelas, assinaturas e blocos posicionáveis.'),
    })
  }

  if (top + bottom >= dimensions.height * 0.55) {
    issues.push({
      tone: 'critical',
      title: studioCopy('export_issues.vertical_margins.title', {}, 'Margens verticais excessivas'),
      description: studioCopy('export_issues.vertical_margins.description', {}, 'O corpo do documento ficará comprimido e pode paginar de forma inesperada.'),
    })
  }

  if (area.width < 120) {
    issues.push({
      tone: 'warning',
      title: studioCopy('export_issues.narrow_area.title', {}, 'Área útil estreita'),
      description: studioCopy('export_issues.narrow_area.description', {}, 'Tabelas analíticas e documentos bilingues podem quebrar linhas em excesso.'),
    })
  }

  if (firstTop < top) {
    issues.push({
      tone: 'warning',
      title: studioCopy('export_issues.first_top_small.title', {}, 'Primeira página com topo menor que o padrão'),
      description: studioCopy('export_issues.first_top_small.description', {}, 'O cabeçalho especial da primeira página pode ficar próximo demais do conteúdo.'),
    })
  }

  if (firstTop > dimensions.height * 0.35) {
    issues.push({
      tone: 'warning',
      title: studioCopy('export_issues.first_top_large.title', {}, 'Primeira página com cabeçalho muito alto'),
      description: studioCopy('export_issues.first_top_large.description', {}, 'Capas e cabeçalhos longos devem ser intencionais para não expulsar conteúdo útil.'),
    })
  }

  return issues
})

const exportSetupStatus = computed(() => {
  if (exportSetupIssues.value.some((issue) => issue.tone === 'critical')) {
    return {
      label: studioCopy('export_status.requires_adjustment.label', {}, 'Requer ajuste'),
      description: studioCopy('export_status.requires_adjustment.description', {}, 'As dimensões podem comprometer o PDF final.'),
      class: 'border-rose-200 bg-rose-50 text-rose-950 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-100',
    }
  }

  if (exportSetupIssues.value.length) {
    return {
      label: studioCopy('export_status.review_before_export.label', {}, 'Rever antes de exportar'),
      description: studioCopy('export_status.review_before_export.description', {}, 'A página é válida, mas há riscos de paginação.'),
      class: 'border-amber-200 bg-amber-50 text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100',
    }
  }

  return {
    label: studioCopy('export_status.safe.label', {}, 'Configuração segura'),
    description: studioCopy('export_status.safe.description', {}, 'Página, margens e área útil estão coerentes.'),
    class: 'border-emerald-200 bg-emerald-50 text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100',
  }
})

const previewStyleVariables = computed(() => ({
  '--studio-document-font': documentFontFamily.value,
  '--studio-page-background-color': safeCssColorValue(props.layoutSchema.page_background_color, '#fffdf7'),
  '--studio-table-header-bg': tableStyleSettings.value.table_header_background,
  '--studio-table-header-color': tableStyleSettings.value.table_header_text_color,
  '--studio-table-border-color': tableStyleSettings.value.table_border_color,
  '--studio-table-font-size': `${tableStyleSettings.value.table_font_size}px`,
  '--studio-table-cell-padding': `${tableStyleSettings.value.table_cell_padding}px`,
  '--studio-table-summary-bg': tableStyleSettings.value.table_summary_background,
  '--studio-table-summary-text-color': tableStyleSettings.value.table_summary_text_color,
  '--studio-table-summary-muted-color': tableStyleSettings.value.table_summary_muted_color,
}))

const previewScopedCss = computed(() => buildReportStudioPreviewCss(props.layoutSchema.styles_css, props.documentBaseCss))

const previewPageKind = computed(() => {
  if (previewDisplayMode.value === 'all') {
    return previewMode.value
  }

  return currentPreviewPage.value === 1 ? 'first-page' : 'following-page'
})

const previewMeta = computed(() => {
  return previewPageKind.value === 'first-page'
    ? {
        title: studioCopy('preview_meta.first_page.title', {}, 'Primeira página'),
        subtitle: studioCopy('preview_meta.first_page.subtitle', {}, 'Capa, destaque e enquadramento inicial.'),
      }
    : {
        title: studioCopy('preview_meta.following_pages.title', {}, 'Páginas seguintes'),
        subtitle: studioCopy('preview_meta.following_pages.subtitle', {}, 'Continuação com cabeçalho padrão e paginação recorrente.'),
    }
})

const conditionalSnippetLibrary = [
  {
    label: 'Secção condicional',
    description: 'Mostra o conteúdo apenas quando a variável tiver valor no PDF gerado.',
    html: `
{if:observations}
<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">
  {observations}
</section>
{endif:observations}`.trim(),
  },
  {
    label: 'Alternativa se vazio',
    description: 'Mostra uma mensagem de fallback quando a variável não tiver valor.',
    html: `
{{ifnot:observations}}
<section style="border:1px dashed #ded3bf; color:#64748b; padding:16px 18px; border-radius:18px; margin:20px 0;">
  Sem observações adicionais registadas.
</section>
{{endif:observations}}`.trim(),
  },
]

const snippetLibraries = {
  analysis: [
    {
      label: 'Capa analítica',
      description: 'Abre o relatório com título, cliente e contexto de emissão.',
      html: `
<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;">
  <div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">{lab_name}</div>
  <h1 style="margin:12px 0 0; font-size:28px;">{report_title}</h1>
  <p style="margin:12px 0 0; font-size:14px; opacity:0.88;">Certificado {certificate_code} · Cliente {customer_name}</p>
</section>`.trim(),
    },
    {
      label: 'Resumo técnico',
      description: 'Bloco com certificado, amostra e data de emissão.',
      html: `
<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;">
  <div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Certificado</div><div style="margin-top:6px; font-weight:700;">{certificate_code}</div></div>
  <div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Código laboratorial</div><div style="margin-top:6px; font-weight:700;">{lab_code}</div></div>
  <div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Emissão</div><div style="margin-top:6px; font-weight:700;">{issue_date}</div></div>
</section>`.trim(),
    },
    { label: 'Tabela de resultados', description: 'Insere a tabela analítica dinâmica.', html: '<section style="margin:20px 0;">{results_table}</section>' },
    { label: 'Incerteza e decisão', description: 'Insere a incerteza expandida e a regra de decisão.', html: '<section style="margin:20px 0;">{uncertainty_statement}<br />{decision_rule}</section>' },
    { label: 'Conclusão', description: 'Bloco para interpretação final ou conclusão técnica.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">{conclusion}</section>' },
    { label: 'Assinatura técnica', description: 'Insere a assinatura técnica do relatório.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  executive: [
    { label: 'Destaque executivo', description: 'Capa com título e narrativa de gestão.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><h1 style="margin:0; font-size:28px;">Resumo executivo</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">Indicadores, risco, capacidade e contexto operacional.</p></section>' },
    { label: 'Resumo KPI', description: 'Quadro de indicadores principais.', html: '<section style="margin:20px 0;">' + studioTemplateTables.indicator + '</section>' },
    { label: 'Destaque de risco', description: 'Área destacada para risco e observações.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;"><p style="margin:0;">Use este espaço para risco, desvios e decisões executivas.</p></section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  proposal: [
    { label: 'Destaque institucional', description: 'Capa editorial com proposta, cliente e subtítulo.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">{{lab_name}}</div><h1 style="margin:12px 0 0; font-size:28px;">Proposta {{proposal_number}}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">Âmbito preparado para {{customer_name}} com enquadramento técnico, comercial e documental.</p></section>' },
    { label: 'Resumo executivo', description: 'Quadro com cliente, local e validade.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Cliente</div><div style="margin-top:6px; font-weight:700;">{{customer_name}}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Local</div><div style="margin-top:6px; font-weight:700;">{{service_location}}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Validade</div><div style="margin-top:6px; font-weight:700;">{{expiry_date}}</div></div></section>' },
    { label: 'Tabela de serviços', description: 'Insere a tabela dinâmica de itens da proposta.', html: '<section style="margin:20px 0;">{items_table}</section>' },
    { label: 'Resumo financeiro', description: 'Insere a tabela de subtotal, desconto, imposto e total.', html: '<section style="margin:20px 0;">{summary_table}</section>' },
    { label: 'Assinaturas', description: 'Linhas de validação para laboratório e cliente.', html: '<section style="margin-top:36px; display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:24px;"><div><div style="border-top:1px solid #0f172a; padding-top:10px; font-size:11px; color:#475569;">Assinatura do laboratório</div></div><div><div style="border-top:1px solid #0f172a; padding-top:10px; font-size:11px; color:#475569;">Aceitação do cliente</div></div></section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  export_certificate: [
    { label: 'Capa de exportação', description: 'Abertura do certificado com exportador e contexto logístico.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">{origin_country} → {destination_country}</div><h1 style="margin:12px 0 0; font-size:28px;">Certificado de Exportação {certificate_number}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">{exporter_name} · {transport_type}</p></section>' },
    { label: 'Resumo logístico', description: 'Mostra origem, destino e local de expedição.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Origem</div><div style="margin-top:6px; font-weight:700;">{origin_city}, {origin_country}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Destino</div><div style="margin-top:6px; font-weight:700;">{destination_city}, {destination_country}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Expedição</div><div style="margin-top:6px; font-weight:700;">{expedition_location}</div></div></section>' },
    { label: 'Tabela de produtos', description: 'Insere os produtos e quantidades exportadas.', html: '<section style="margin:20px 0;">{products_table}</section>' },
    { label: 'Observações de expedição', description: 'Callout para remarks e conformidade logística.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">{remarks}</section>' },
    { label: 'Assinatura técnica', description: 'Insere o bloco de validação final.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  import_certificate: [
    { label: 'Capa de importação', description: 'Abertura do certificado com importador e contexto logístico.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">Destino {destination_country}</div><h1 style="margin:12px 0 0; font-size:28px;">Certificado de Importação {certificate_number}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">{importer_name} · {transport_type}</p></section>' },
    { label: 'Resumo logístico', description: 'Mostra portos, destino e operador logístico.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Importador</div><div style="margin-top:6px; font-weight:700;">{importer_name}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Porto de saída</div><div style="margin-top:6px; font-weight:700;">{port_exit}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Porto de entrada</div><div style="margin-top:6px; font-weight:700;">{port_entry}</div></div></section>' },
    { label: 'Tabela de lotes', description: 'Insere os produtos, lotes, validade e quantidade.', html: '<section style="margin:20px 0;">{items_table}</section>' },
    { label: 'Observações técnicas', description: 'Callout para remarks e enquadramento da importação.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">{remarks}</section>' },
    { label: 'Assinatura técnica', description: 'Insere o bloco de validação final.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  quote: [
    { label: 'Capa comercial', description: 'Abertura editorial da proforma com cliente e validade.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">Proposta comercial</div><h1 style="margin:12px 0 0; font-size:28px;">Proforma {quote_number}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">{customer_name} · Validade até {expiry_date}</p></section>' },
    { label: 'Resumo executivo', description: 'Mostra cliente, local e validade.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Cliente</div><div style="margin-top:6px; font-weight:700;">{customer_name}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Local</div><div style="margin-top:6px; font-weight:700;">{service_location}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Validade</div><div style="margin-top:6px; font-weight:700;">{expiry_date}</div></div></section>' },
    { label: 'Tabela de itens', description: 'Insere os itens e valores da proforma.', html: '<section style="margin:20px 0;">{items_table}</section>' },
    { label: 'Resumo financeiro', description: 'Subtotal, IVA e total.', html: '<section style="margin:20px 0;">{summary_table}</section>' },
    { label: 'Observações', description: 'Callout com condições comerciais.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">{observations}</section>' },
    { label: 'Assinatura comercial', description: 'Validação final da emissão.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  invoice: [
    { label: 'Capa fiscal', description: 'Abertura editorial da factura com cliente e vencimento.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">Documento fiscal</div><h1 style="margin:12px 0 0; font-size:28px;">Factura {document_number}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">{customer_name} · Vencimento {due_date}</p></section>' },
    { label: 'Resumo comercial', description: 'Mostra cliente, local e vencimento.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Cliente</div><div style="margin-top:6px; font-weight:700;">{customer_name}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Local</div><div style="margin-top:6px; font-weight:700;">{service_location}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Vencimento</div><div style="margin-top:6px; font-weight:700;">{due_date}</div></div></section>' },
    { label: 'Tabela de itens', description: 'Itens facturados.', html: '<section style="margin:20px 0;">{items_table}</section>' },
    { label: 'Resumo financeiro', description: 'Subtotal, IVA e total.', html: '<section style="margin:20px 0;">{summary_table}</section>' },
    { label: 'Observações', description: 'Callout com condições fiscais/comerciais.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">{observations}</section>' },
    { label: 'Assinatura financeira', description: 'Validação da emissão.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  receipt: [
    { label: 'Capa de recibo', description: 'Abertura editorial do recibo.', html: '<section style="padding:32px; border-radius:24px; background:#061f46; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">Comprovativo de pagamento</div><h1 style="margin:12px 0 0; font-size:28px;">Recibo {document_number}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">{customer_name} · {payment_type}</p></section>' },
    { label: 'Resumo da liquidação', description: 'Mostra cliente, local e forma de pagamento.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Cliente</div><div style="margin-top:6px; font-weight:700;">{customer_name}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Local</div><div style="margin-top:6px; font-weight:700;">{service_location}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Pagamento</div><div style="margin-top:6px; font-weight:700;">{payment_type}</div></div></section>' },
    { label: 'Tabela de liquidações', description: 'Facturas e valores pagos.', html: '<section style="margin:20px 0;">{items_table}</section>' },
    { label: 'Resumo do recebido', description: 'Total recebido.', html: '<section style="margin:20px 0;">{summary_table}</section>' },
    { label: 'Observações', description: 'Notas de tesouraria.', html: '<section style="border-left:4px solid #d9b05f; background:#fffaf0; padding:18px 20px; border-radius:18px; margin:20px 0;">{observations}</section>' },
    { label: 'Assinatura de tesouraria', description: 'Confirmação final da liquidação.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
  credit_note: [
    { label: 'Capa de rectificação', description: 'Abertura editorial da nota de crédito.', html: '<section style="padding:32px; border-radius:24px; background:#b42332; color:#ffffff; margin-bottom:24px;"><div style="font-size:11px; letter-spacing:0.18em; text-transform:uppercase; opacity:0.8;">Rectificação comercial</div><h1 style="margin:12px 0 0; font-size:28px;">Nota de Crédito {document_number}</h1><p style="margin:12px 0 0; font-size:14px; opacity:0.88;">{customer_name} · {reason_label}</p></section>' },
    { label: 'Resumo da rectificação', description: 'Cliente, local e motivo.', html: '<section style="display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:20px;"><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Cliente</div><div style="margin-top:6px; font-weight:700;">{customer_name}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Local</div><div style="margin-top:6px; font-weight:700;">{service_location}</div></div><div style="border:1px solid #cbd5e1; border-radius:18px; padding:14px;"><div style="font-size:10px; text-transform:uppercase; letter-spacing:0.12em; color:#64748b;">Motivo</div><div style="margin-top:6px; font-weight:700;">{reason_label}</div></div></section>' },
    { label: 'Tabela de rectificação', description: 'Itens rectificados.', html: '<section style="margin:20px 0;">{items_table}</section>' },
    { label: 'Resumo da nota', description: 'Total da rectificação.', html: '<section style="margin:20px 0;">{summary_table}</section>' },
    { label: 'Observações', description: 'Notas de rectificação.', html: '<section style="border-left:4px solid #dc2626; background:#fef2f2; padding:18px 20px; border-radius:18px; margin:20px 0;">{observations}</section>' },
    { label: 'Assinatura financeira', description: 'Validação da nota.', html: '<section style="margin-top:24px;">{signature_block}</section>' },
    { label: 'Quebra de página', description: 'Inicia explicitamente uma nova página na pré-visualização e no PDF.', html: '<pagebreak />' },
  ],
}

const snippetLibrary = computed(() => {
  return [
    ...(snippetLibraries[props.form.studio_type] ?? snippetLibraries.analysis),
    ...conditionalSnippetLibrary,
  ]
})

function currentCanvasSurface() {
  return snippetTarget.value === 'styles_css' ? 'content' : snippetTarget.value
}

function nextCanvasZIndex(surface = currentCanvasSurface(), minimum = 10) {
  const zIndexes = canvasBlocks.value
    .filter((block) => block.surface === surface)
    .map((block) => Number(block.z_index || 0))

  if (!zIndexes.length) {
    return minimum
  }

  return clamp(Math.max(...zIndexes) + 1, minimum, 999)
}

function canvasBlockAssetMetadata(asset) {
  return {
    asset_id: asset.id || '',
    asset_label: asset.label || '',
    asset_source: asset.source || '',
    asset_mime_type: asset.mime_type || '',
    asset_size: asset.size || null,
  }
}

function canvasBlockKindForAsset(asset, preferredKind = null) {
  if (preferredKind && blockKindOptions.some((option) => option.value === preferredKind)) {
    return preferredKind
  }

  const descriptor = `${asset.kind || ''} ${asset.source || ''} ${asset.label || ''}`.toLowerCase()

  if (descriptor.includes('assinatura') || descriptor.includes('signature')) {
    return 'signature'
  }

  if (descriptor.includes('carimbo') || descriptor.includes('selo') || descriptor.includes('stamp')) {
    return 'stamp'
  }

  if (descriptor.includes('chart') || descriptor.includes('gráfico') || descriptor.includes('grafico')) {
    return 'chart_snapshot'
  }

  return 'image'
}

function addMediaCanvasBlockFromAsset(asset, options = {}) {
  const assetUrl = mediaAssetDocumentUrl(asset)

  if (!assetUrl) {
    return null
  }

  const surface = options.surface || currentCanvasSurface()
  const blockKind = canvasBlockKindForAsset(asset, options.blockKind)
  const pageNumber = currentPreviewSegment.value
  const pageScope = surface === 'content'
    ? (pageNumber > 1 ? 'specific' : 'first')
    : 'all'
  const shared = {
    ...canvasBlockAssetMetadata(asset),
    surface,
    page_scope: pageScope,
    page_number: pageScope === 'specific' ? pageNumber : null,
    z_index: nextCanvasZIndex(surface, blockKind === 'stamp' ? 40 : 10),
  }

  if (blockKind === 'signature') {
    return canvas.add({
      ...shared,
      title: `Assinatura · ${asset.label || 'media'}`,
      block_kind: 'signature',
      content_html: '',
      signature_label: 'Assinatura autorizada',
      signature_name: asset.label || '{{lab_name}}',
      signature_title: asset.source || 'Documento',
      signature_image: assetUrl,
      x: 52,
      y: surface === 'content' ? 64 : 18,
      width: 40,
      min_height: 128,
      padding: 16,
      border_radius: 24,
      background_color: 'rgba(255,255,255,0.92)',
      border_width: 1,
      border_color: 'rgba(148,163,184,0.28)',
      shadow_preset: 'soft',
    })
  }

  if (blockKind === 'stamp') {
    return canvas.add({
      ...shared,
      title: `Carimbo · ${asset.label || 'media'}`,
      block_kind: 'stamp',
      content_html: '',
      image_url: assetUrl,
      image_alt: asset.label || 'Carimbo',
      x: 70,
      y: 8,
      width: 24,
      min_height: 128,
      padding: 0,
      border_radius: 999,
      background_color: 'transparent',
      opacity: 0.9,
      rotation_deg: -8,
      shadow_preset: 'stamp',
      image_fit: 'contain',
      image_position: 'center center',
    })
  }

  if (blockKind === 'chart_snapshot') {
    return Object.assign(canvas.insert('chart_snapshot', assetUrl), shared, {
      title: `Gráfico · ${asset.label || 'media'}`,
      chart_title: asset.label || 'Gráfico do relatório',
      chart_labels: [],
      chart_values: [],
    })
  }

  return canvas.add({
    ...shared,
    title: `Imagem · ${asset.label || 'media'}`,
    block_kind: 'image',
    content_html: '',
    image_url: assetUrl,
    image_alt: asset.label || 'Imagem do documento',
    image_fit: 'contain',
    image_position: 'center center',
    x: 8,
    y: 14,
    width: 42,
    min_height: 200,
    padding: 0,
    border_radius: 22,
    background_color: 'transparent',
    shadow_preset: 'none',
  })
}

function addTextCanvasBlock() {
  canvas.add({
    title: 'Texto editorial',
    block_kind: 'rich_text',
    content_html: '<p>Escreva aqui o conteúdo editorial do documento.</p>',
    width: 46,
    min_height: 120,
    padding: 18,
    border_radius: 24,
    background_color: 'rgba(255,255,255,0.92)',
    border_width: 1,
    border_color: 'rgba(148,163,184,0.28)',
    shadow_preset: 'soft',
  })
}

function addCalloutCanvasBlock() {
  canvas.add({
    title: 'Destaque técnico',
    block_kind: 'rich_text',
    content_html: '<p><strong>Destaque técnico</strong></p><p>Use este bloco para observações, decisão, risco ou notas de auditoria.</p>',
    x: 8,
    y: 18,
    width: 58,
    min_height: 150,
    padding: 22,
    border_radius: 28,
    background_color: '#f7f1e7',
    border_width: 1,
    border_color: 'rgba(217,176,95,0.55)',
    shadow_preset: 'soft',
  })
}

function applyAssetToSelectedBlock(assetUrl, field = 'image_url') {
  if (!selectedCanvasBlock.value || !assetUrl) {
    return
  }

  selectedCanvasBlock.value[field] = assetUrl
}

function mediaFieldLabel(field) {
  return {
    background_image: 'fundo do bloco',
    chart_image_url: 'imagem do gráfico',
    image_url: 'imagem principal',
    signature_image: 'assinatura',
  }[field] || 'media'
}

function selectedBlockDefaultMediaField(block = selectedCanvasBlock.value) {
  if (!block) {
    return 'image_url'
  }

  if (block.block_kind === 'signature') {
    return 'signature_image'
  }

  if (block.block_kind === 'chart_snapshot') {
    return 'chart_image_url'
  }

  return 'image_url'
}

function openSelectedBlockMediaPicker(field = null) {
  if (!selectedCanvasBlock.value) {
    return
  }

  media.open('selected-block', field || selectedBlockDefaultMediaField())
}

function applyRecentImage(asset) {
  const block = selectedCanvasBlock.value
  const field = selectedBlockDefaultMediaField()
  media.choose(asset, image => {
    if (block === selectedCanvasBlock.value) applyAssetToSelectedBlock(mediaAssetDocumentUrl(image), field)
  })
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
    applyAssetToDocumentBackground(assetUrl)
  }

  if (media.target.scope === 'new-canvas-block') {
    addMediaCanvasBlockFromAsset(asset, {
      blockKind: media.target.blockKind,
    })
  }

  if (media.target.scope === 'selected-block') {
    applyAssetToSelectedBlock(assetUrl, media.target.field)
  }
}

function applyAssetToDocumentBackground(assetUrl) {
  if (!assetUrl) {
    return
  }

  props.layoutSchema.background_image_path = assetUrl
  props.layoutSchema.background_size = props.layoutSchema.background_size || 'cover'
  props.layoutSchema.background_position = props.layoutSchema.background_position || 'center center'
  props.layoutSchema.background_repeat = props.layoutSchema.background_repeat || 'no-repeat'
  mediaAssetUrl.value = assetUrl
}

function canvasBlockShadow(block) {
  return canvasShadowPresets.find((preset) => preset.value === (block.shadow_preset || 'soft'))?.css || canvasShadowPresets[1].css
}

function blockSurfaceLabel(surface) {
  return canvasSurfaceOptions.find((option) => option.value === surface)?.label ?? surface
}

function blockKindLabel(kind) {
  return blockKindOptions.find((option) => option.value === kind)?.label ?? kind
}

function presetBodyHtml(studioType) {
  const snippets = snippetLibraries[studioType] || snippetLibraries.analysis

  return snippets
    .filter((snippet) => !snippet.html.includes('<pagebreak'))
    .map((snippet) => snippet.html)
    .join('\n\n')
}

function normalisePresetCanvasBlocks(preset, layoutPreset) {
  const sourceBlocks = Array.isArray(layoutPreset.canvas_blocks)
    ? layoutPreset.canvas_blocks
    : Array.isArray(preset.canvas_blocks)
      ? preset.canvas_blocks
      : []

  return sourceBlocks.map((block, index) => canvas.create({
    ...block,
    id: block.id || `preset-${preset.slug || preset.category || 'studio'}-${index + 1}`,
    surface: block.surface || 'content',
    page_scope: block.page_scope || (block.surface === 'content' ? 'first' : 'all'),
  }))
}

function replaceReactiveObject(target, values) {
  Object.keys(target).forEach((key) => {
    delete target[key]
  })

  Object.assign(target, values)
}

function themeDefaultsForPreset(themeKey) {
  const theme = themeCatalog[themeKey] || themeCatalog.corporate

  return {
    first_page_header_html: theme.firstPageHeaderHtml,
    default_header_html: theme.defaultHeaderHtml,
    footer_html: theme.footerHtml,
    styles_css: theme.styles,
  }
}

function normalisePresetLayout(studioType, preset, layoutPreset, presetCanvasBlocks) {
  const themeKey = preset.theme_preset || (studioType === 'analysis' ? 'compliance' : 'corporate')
  const themeDefaults = themeDefaultsForPreset(themeKey)

  return {
    first_page_header_html: layoutPreset.first_page_header_html || themeDefaults.first_page_header_html || '',
    default_header_html: layoutPreset.default_header_html || themeDefaults.default_header_html || '',
    footer_html: layoutPreset.footer_html || themeDefaults.footer_html || '',
    body_html: preset.body_html || layoutPreset.body_html || presetBodyHtml(studioType),
    styles_css: layoutPreset.styles_css || themeDefaults.styles_css || '',
    sections: Array.isArray(layoutPreset.sections) ? layoutPreset.sections : [],
    variable_catalog: Array.isArray(layoutPreset.variable_catalog) ? layoutPreset.variable_catalog : [],
    canvas_blocks: presetCanvasBlocks,
    document_font_family: layoutPreset.document_font_family || 'Manrope, DejaVu Sans, sans-serif',
    background_image_path: layoutPreset.background_image_path || preset.background_image_path || '',
    background_size: layoutPreset.background_size || preset.background_size || 'cover',
    background_position: layoutPreset.background_position || preset.background_position || 'center center',
    background_repeat: layoutPreset.background_repeat || preset.background_repeat || 'no-repeat',
    table_header_background: layoutPreset.table_header_background || '#143d37',
    table_header_text_color: layoutPreset.table_header_text_color || '#ffffff',
    table_border_color: layoutPreset.table_border_color || '#ded3bf',
    table_font_size: numericSetting(layoutPreset.table_font_size, 10),
    table_cell_padding: numericSetting(layoutPreset.table_cell_padding, 8),
    show_canvas_grid: typeof layoutPreset.show_canvas_grid === 'boolean' ? layoutPreset.show_canvas_grid : true,
    show_canvas_rulers: typeof layoutPreset.show_canvas_rulers === 'boolean' ? layoutPreset.show_canvas_rulers : true,
    snap_to_grid: typeof layoutPreset.snap_to_grid === 'boolean' ? layoutPreset.snap_to_grid : true,
    snap_grid_size: clamp(Math.round(numericSetting(layoutPreset.snap_grid_size, 4)), 1, 24),
    page_safe_area: typeof layoutPreset.page_safe_area === 'boolean' ? layoutPreset.page_safe_area : true,
  }
}

function normalisePresetExportSettings(exportPreset = {}) {
  return {
    paper_size: exportPreset.paper_size || 'A4',
    custom_page_width: exportPreset.custom_page_width ?? null,
    custom_page_height: exportPreset.custom_page_height ?? null,
    orientation: exportPreset.orientation || 'P',
    margin_top: numericSetting(exportPreset.margin_top, 20),
    margin_bottom: numericSetting(exportPreset.margin_bottom, 22),
    margin_left: numericSetting(exportPreset.margin_left, 14),
    margin_right: numericSetting(exportPreset.margin_right, 14),
    first_page_margin_top: numericSetting(exportPreset.first_page_margin_top, 56),
  }
}

function ensureCustomPageDefaults() {
  if (!Number.isFinite(Number(props.exportSettings.custom_page_width)) || Number(props.exportSettings.custom_page_width) < 50) {
    props.exportSettings.custom_page_width = pageSizeCatalog.A4.width
  }

  if (!Number.isFinite(Number(props.exportSettings.custom_page_height)) || Number(props.exportSettings.custom_page_height) < 50) {
    props.exportSettings.custom_page_height = pageSizeCatalog.A4.height
  }
}

function applyPageFormat(option) {
  props.exportSettings.paper_size = option.value

  if (option.value === 'custom') {
    ensureCustomPageDefaults()
  }
}

function applyMarginProfile(profile) {
  Object.assign(props.exportSettings, profile.values)
}

function rendererIsAvailable(renderer) {
  if (!renderer || ['internal', 'canva'].includes(renderer)) {
    return true
  }

  return Boolean(props.rendererCapabilities?.[renderer]?.available)
}

function preferredRendererForPreset(preset) {
  if (preset.renderer && rendererIsAvailable(preset.renderer)) {
    return preset.renderer
  }

  if (props.rendererCapabilities?.chrome?.available) {
    return 'chrome'
  }

  return 'internal'
}

const pendingPreset = shallowRef(null)

function applyBaseModelPreset(source) {
  if (!pendingPreset.value && (props.form.isDirty || props.initialDraftLabel)) {
    pendingPreset.value = source
    return
  }

  // Presets arrive as JSON with nested Vue proxies. Detach the whole model once.
  const preset = JSON.parse(JSON.stringify(source))
  pendingPreset.value = null
  const studioType = preset.category || 'analysis'
  const layoutPreset = preset.layout_schema || {}
  const exportPreset = preset.export_settings || {}
  const presetCanvasBlocks = normalisePresetCanvasBlocks(preset, layoutPreset)
  const nextLayout = normalisePresetLayout(studioType, preset, layoutPreset, presetCanvasBlocks)
  const nextExportSettings = normalisePresetExportSettings(exportPreset)

  props.form.name = preset.name
  props.form.studio_type = studioType
  props.form.renderer = preferredRendererForPreset(preset)
  props.form.theme_preset = preset.theme_preset || (studioType === 'analysis' ? 'compliance' : 'corporate')
  props.form.description = preset.description
  props.form.status = props.form.status || 'draft'

  replaceReactiveObject(props.layoutSchema, nextLayout)
  replaceReactiveObject(props.exportSettings, nextExportSettings)
  mediaAssetUrl.value = props.layoutSchema.background_image_path || ''
  activePreviewPage.value = 1
  selectedCanvasBlockId.value = props.layoutSchema.canvas_blocks.find((block) => !block.is_locked)?.id
    || props.layoutSchema.canvas_blocks[0]?.id
    || null
  activeStudioPane.value = 'compose'
}

function previewHeaderHtmlForPage(pageNumber) {
  const html = pageNumber === 1
    ? props.layoutSchema.first_page_header_html
    : props.layoutSchema.default_header_html

  return interpolatePreviewHtml(html)
}

function previewFooterHtmlForPage(pageNumber, totalPages) {
  return interpolatePreviewHtml(props.layoutSchema.footer_html || '', {
    PAGENO: String(pageNumber),
    nbpg: String(totalPages),
  })
}

function setPreviewPage(pageNumber) {
  activePreviewPage.value = clamp(pageNumber, 1, Math.max(previewPages.value.length, 1))
}

function showPreviewScope(scope) {
  previewMode.value = scope
  previewDisplayMode.value = 'paged'

  if (scope === 'first-page') {
    setPreviewPage(1)

    return
  }

  setPreviewPage(Math.max(2, currentPreviewPage.value))
}

function stepPreviewPage(direction) {
  setPreviewPage(currentPreviewPage.value + direction)
}

function clamp(value, min, max) {
  return Math.min(max, Math.max(min, value))
}

const tableStyleSettings = computed(() => ({
  table_header_background: safeCssColorValue(props.layoutSchema.table_header_background, '#0f172a'),
  table_header_text_color: safeCssColorValue(props.layoutSchema.table_header_text_color, '#ffffff'),
  table_border_color: safeCssColorValue(props.layoutSchema.table_border_color, '#cbd5e1'),
  table_font_size: props.layoutSchema.table_font_size || 10,
  table_cell_padding: props.layoutSchema.table_cell_padding || 8,
  table_summary_background: safeCssColorValue(props.layoutSchema.table_summary_background, '#fffdf7'),
  table_summary_text_color: safeCssColorValue(props.layoutSchema.table_summary_text_color, '#15231f'),
  table_summary_muted_color: safeCssColorValue(props.layoutSchema.table_summary_muted_color, '#64748b'),
}))

const tablePreviewHeaderStyle = computed(() => ({
  backgroundColor: tableStyleSettings.value.table_header_background,
  borderColor: tableStyleSettings.value.table_border_color,
  color: tableStyleSettings.value.table_header_text_color,
  fontSize: `${tableStyleSettings.value.table_font_size}px`,
  padding: `${tableStyleSettings.value.table_cell_padding}px`,
}))

const tablePreviewCellStyle = computed(() => ({
  borderColor: tableStyleSettings.value.table_border_color,
  fontSize: `${tableStyleSettings.value.table_font_size}px`,
  padding: `${tableStyleSettings.value.table_cell_padding}px`,
}))

const tablePreviewSummaryStyle = computed(() => ({
  backgroundColor: tableStyleSettings.value.table_summary_background,
  borderColor: tableStyleSettings.value.table_border_color,
  color: tableStyleSettings.value.table_summary_text_color,
}))

const tablePreviewSummaryMutedStyle = computed(() => ({
  color: tableStyleSettings.value.table_summary_muted_color,
}))

const activeTableStylePresetKey = computed(() => {
  return tableStylePresets.find((preset) => tableStylePresetIsActive(preset))?.key || null
})

function colorInputValue(value, fallback = '#0f172a') {
  return normalizedHexColor(value, fallback)
}

function setSelectedBlockColor(field, value) {
  if (!selectedCanvasBlock.value) {
    return
  }

  selectedCanvasBlock.value[field] = value
}

function normalizeTableStyleValue(value) {
  return String(value ?? '').trim().toLowerCase()
}

function tableStylePresetIsActive(preset) {
  return Object.entries(preset.values).every(([key, value]) => {
    return normalizeTableStyleValue(props.layoutSchema[key]) === normalizeTableStyleValue(value)
  })
}

function applyTableStylePreset(preset) {
  Object.assign(props.layoutSchema, preset.values)
  syncTableStylesCss()
}

function syncTableStylesCss() {
  const settings = tableStyleSettings.value
  const generatedCss = [
    '/* studio-table-controls:start */',
    'table{width:100% !important;border-collapse:collapse !important;}',
    `th{background:${settings.table_header_background} !important;color:${settings.table_header_text_color} !important;font-size:${settings.table_font_size}px !important;letter-spacing:0.04em !important;text-transform:uppercase !important;}`,
    `th,td{border:1px solid ${settings.table_border_color} !important;padding:${settings.table_cell_padding}px !important;vertical-align:top !important;}`,
    '.document-summary-table{border-collapse:separate !important;border-spacing:0 8px !important;}',
    '.document-summary-table td{border:0 !important;padding:4px !important;}',
    `.document-summary-cell{background:${settings.table_summary_background} !important;border:1px solid ${settings.table_border_color} !important;border-radius:18px !important;padding:14px !important;vertical-align:top !important;}`,
    `.document-summary-cell .label{color:${settings.table_summary_muted_color} !important;}`,
    `.document-summary-cell .value{color:${settings.table_summary_text_color} !important;}`,
    `.document-summary-cell .muted{color:${settings.table_summary_muted_color} !important;}`,
    `.document-financial-summary td{color:${settings.table_summary_text_color};}`,
    '/* studio-table-controls:end */',
  ].join('\n')

  props.layoutSchema.styles_css = String(props.layoutSchema.styles_css || '')
    .replace(/\/\* studio-table-controls:start \*\/[\s\S]*?\/\* studio-table-controls:end \*\//, '')
    .trim()

  props.layoutSchema.styles_css = `${props.layoutSchema.styles_css}\n\n${generatedCss}`.trim()
}

function syncDocumentStylesCss() {
  const generatedCss = [
    '/* studio-document-controls:start */',
    `body{font-family:${documentFontFamily.value};}`,
    '/* studio-document-controls:end */',
  ].join('\n')

  props.layoutSchema.styles_css = String(props.layoutSchema.styles_css || '')
    .replace(/\/\* studio-document-controls:start \*\/[\s\S]*?\/\* studio-document-controls:end \*\//, '')
    .trim()

  props.layoutSchema.styles_css = `${generatedCss}\n\n${props.layoutSchema.styles_css}`.trim()
}

// A free-form document declares its own fields: each is a {token} of the body,
// typed in by whoever issues the document.
const fieldKeyPattern = /^[a-z][a-z0-9_]{1,39}$/
const isCustomDocument = computed(() => props.form.studio_type === 'custom')
const customFields = computed(() => (Array.isArray(props.layoutSchema.custom_fields) ? props.layoutSchema.custom_fields : []))
const customFieldTypes = [
  { value: 'text', label: 'Texto curto' },
  { value: 'long_text', label: 'Texto longo' },
  { value: 'date', label: 'Data' },
  { value: 'number', label: 'Número' },
]

function fieldKeyFrom(label) {
  const key = String(label || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 40)

  return /^[a-z]/.test(key) ? key : `campo_${key}`.slice(0, 40)
}

function addCustomField() {
  if (!Array.isArray(props.layoutSchema.custom_fields)) {
    props.layoutSchema.custom_fields = []
  }

  let index = props.layoutSchema.custom_fields.length + 1
  while (props.layoutSchema.custom_fields.some((field) => field.key === `campo_${index}`)) {
    index += 1
  }

  props.layoutSchema.custom_fields.push({ key: `campo_${index}`, label: `Campo ${index}`, type: 'text', sample: '', required: false })
}

function removeCustomField(index) {
  props.layoutSchema.custom_fields.splice(index, 1)
}

// A field named before its key was touched takes its key from the name.
function renameCustomField(field, label) {
  const derivedFromOldLabel = !field.key || field.key === fieldKeyFrom(field.label) || /^campo_\d+$/.test(field.key)
  field.label = label

  if (derivedFromOldLabel) {
    field.key = fieldKeyFrom(label)
  }
}

function customFieldError(index, attribute) {
  return props.form.errors?.[`layout_schema.custom_fields.${index}.${attribute}`] || ''
}

function applyBackgroundImage() {
  applyAssetToDocumentBackground(mediaAssetUrl.value)
}

// The letterhead, running header and footer of a controlled document carry its
// identification, revision and page numbering: a theme restyles, it never replaces them.
function isControlledDocumentSurface(html) {
  return /class="doc-(?:letterhead|running|footer)\b/.test(String(html || ''))
}

function themeMayReplaceSurface(html, defaultMarker) {
  return !html || (!isControlledDocumentSurface(html) && html.includes(defaultMarker))
}

function applyThemePreset(themeKey) {
  const theme = themeCatalog[themeKey]

  if (!theme) {
    return
  }

  props.form.theme_preset = themeKey
  props.layoutSchema.styles_css = theme.styles
  props.layoutSchema.document_font_family = props.layoutSchema.document_font_family || 'Manrope, DejaVu Sans, sans-serif'

  if (themeMayReplaceSurface(props.layoutSchema.first_page_header_html, '{{lab_name}}')) {
    props.layoutSchema.first_page_header_html = theme.firstPageHeaderHtml
  }

  if (themeMayReplaceSurface(props.layoutSchema.default_header_html, '{{document_code}}')) {
    props.layoutSchema.default_header_html = theme.defaultHeaderHtml
  }

  if (themeMayReplaceSurface(props.layoutSchema.footer_html, '{PAGENO}/{nbpg}')) {
    props.layoutSchema.footer_html = theme.footerHtml
  }
}

function syncAssetUrlFromBackground() {
  mediaAssetUrl.value = props.layoutSchema.background_image_path || ''
}

function studioPayload() {
  return {
    name: props.form.name || '',
    studio_type: props.form.studio_type,
    renderer: props.form.renderer,
    status: props.form.status || 'draft',
    is_default: Boolean(props.form.is_default),
    theme_preset: props.form.theme_preset || 'corporate',
    canva_design_url: props.form.canva_design_url || '',
    description: props.form.description || '',
    layout_schema: props.layoutSchema,
    export_settings: props.exportSettings,
  }
}

function filenameFromResponse(response, fallback = 'report-studio-draft-preview.pdf') {
  const contentDisposition = response?.headers?.['content-disposition'] || ''
  const match = contentDisposition.match(/filename="?([^";]+)"?/i)

  return match?.[1] || fallback
}

function downloadBlob(blob, filename) {
  const objectUrl = window.URL.createObjectURL(blob)
  const link = document.createElement('a')

  link.href = objectUrl
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.URL.revokeObjectURL(objectUrl)
}

async function previewErrorMessage(error) {
  const fallback = studioCopy('draft_preview.error', {}, 'Não foi possível gerar a pré-visualização PDF deste rascunho.')
  const payload = error?.response?.data

  if (payload instanceof Blob) {
    const text = await payload.text()

    try {
      const json = JSON.parse(text)
      const firstError = Object.values(json.errors || {}).flat()[0]

      return json.message || firstError || fallback
    } catch {
      return text || fallback
    }
  }

  return error?.response?.data?.message || error?.message || fallback
}

async function previewDraftPdf() {
  draftPreviewError.value = ''

  if (!props.draftPreviewHref) {
    draftPreviewError.value = studioCopy('draft_preview.missing_route', {}, 'A rota de pré-visualização do rascunho não está disponível.')

    return
  }

  if (rendererSelectionUnavailable.value) {
    draftPreviewError.value = studioCopy('draft_preview.renderer_unavailable', {}, 'Este renderizador precisa de um driver instalado no servidor antes de pré-visualizar.')

    return
  }

  syncTableStylesCss()
  syncDocumentStylesCss()
  normalizeCanvasBlockPlacements()
  props.layoutSchema.variable_catalog = translatedPlaceholders.value
  draftPreviewBusy.value = true

  try {
    const response = await axios.post(props.draftPreviewHref, studioPayload(), {
      responseType: 'blob',
    })

    downloadBlob(response.data, filenameFromResponse(response))
  } catch (error) {
    draftPreviewError.value = await previewErrorMessage(error)
  } finally {
    draftPreviewBusy.value = false
  }
}

function submit() {
  if (rendererSelectionUnavailable.value) {
    if (typeof props.form.setError === 'function') {
      props.form.setError('renderer', 'Este renderizador precisa de um driver instalado no servidor antes de poder ser guardado.')
    }

    return
  }

  syncTableStylesCss()
  syncDocumentStylesCss()
  normalizeCanvasBlockPlacements()
  props.layoutSchema.variable_catalog = translatedPlaceholders.value
  emit('submit')
}
</script>

<template>
  <div class="report-studio-shell space-y-5 font-sans">
    <component :is="'style'" v-text="previewScopedCss" />

    <div class="ds-panel text-[var(--ds-text)]">
      <div class="flex flex-wrap items-center justify-between gap-3 p-4">
        <div class="min-w-0 break-words">
          <h2 class="text-base font-bold">{{ props.initialDraftLabel || props.form.name || 'Novo modelo' }}</h2>
          <p class="mt-1 text-sm text-[var(--ds-text-muted)]">
            {{ studioStatusOptions.find(option => option.value === props.form.status)?.label }}
            <span v-if="props.form.isDirty"> · Alterações por guardar</span>
          </p>
        </div>
        <div class="flex w-full flex-wrap gap-2 sm:w-auto">
          <button
            type="button"
            class="ds-button ds-button-secondary flex-1 sm:flex-auto"
            :disabled="draftPreviewBusy || props.form.processing"
            @click="previewDraftPdf"
          >
            <EyeIcon class="h-4 w-4" />
            {{ draftPreviewBusy ? studioCopy('draft_preview.generating', {}, 'A gerar PDF...') : studioCopy('draft_preview.action', {}, 'Pré-visualizar PDF') }}
          </button>
          <button
            type="button"
            class="ds-button ds-button-primary flex-1 sm:flex-auto"
            :disabled="props.form.processing"
            @click="submit"
          >
            {{ props.form.processing ? 'A guardar...' : props.submitLabel }}
          </button>
        </div>
      </div>
      <p v-if="draftPreviewError" role="alert" class="mx-5 mb-4 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-800 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-100">
        {{ draftPreviewError }}
      </p>
      <p v-if="props.form.hasErrors" role="alert" class="mx-4 mb-4 text-sm font-semibold text-[var(--pl-bad)]">
        {{ Object.values(props.form.errors).join(' ') }}
      </p>
      <nav class="grid grid-cols-2 border-t border-[var(--ds-border)] sm:grid-cols-4" aria-label="Etapas do editor documental">
        <button
          v-for="pane in studioPanes"
          :key="pane.value"
          type="button"
          class="min-h-12 border-b-2 px-3 py-2 text-left text-sm font-semibold"
          :aria-pressed="activeStudioPane === pane.value"
          :class="activeStudioPane === pane.value
            ? 'border-[var(--pl-accent)] bg-[var(--ds-panel-subtle)] text-[var(--pl-accent)]'
            : 'border-transparent text-[var(--ds-text-muted)] hover:text-[var(--ds-text)]'"
          @click="selectStudioPane(pane.value, $event)"
        >
          {{ pane.label }}
          <span class="mt-1 hidden text-xs font-medium text-[var(--ds-text-soft)] lg:block">{{ pane.description }}</span>
        </button>
      </nav>
    </div>

    <section class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2" aria-label="Controlo de qualidade do modelo">
      <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
        <span class="inline-flex border px-2 py-1 text-xs font-bold" :class="studioQualityStatus.class">{{ studioQualityStatus.label }}</span>
        <button
          v-if="studioQualityIssues.length"
          type="button"
          class="text-left text-sm font-semibold text-[var(--pl-accent)] underline underline-offset-4"
          @click="focusQualityIssue(studioQualityIssues[0])"
        >
          {{ studioQualityIssues[0].title }}<span v-if="studioQualityIssues.length > 1"> (+{{ studioQualityIssues.length - 1 }})</span>
        </button>
        <span v-else class="text-sm text-[var(--ds-text-muted)]">{{ studioQualityStatus.description }}</span>
      </div>
      <dl class="flex flex-wrap gap-x-4 gap-y-1 text-xs">
        <div v-for="metric in studioQualityMetrics" :key="metric.label" class="flex items-baseline gap-1">
          <dt class="text-[var(--ds-text-muted)]">{{ metric.label }}</dt>
          <dd class="font-bold tabular-nums">{{ metric.value }}</dd>
        </div>
      </dl>
      <button v-if="rendererCssRisks.length" type="button" class="ds-button ds-button-secondary" @click="preferChromeRenderer">
        {{ props.rendererCapabilities?.chrome?.available ? 'Usar Chrome PDF' : 'Rever saída PDF' }}
      </button>
    </section>

    <ConfirmDialog
      v-if="pendingPreset"
      title="Substituir o conteúdo do modelo?"
      :description="'O modelo «' + pendingPreset.name + '» vai substituir o conteúdo e as definições actuais.'"
      confirm="Substituir conteúdo"
      cancel="Manter conteúdo"
      variant="danger"
      @canceled="pendingPreset = null"
      @confirmed="applyBaseModelPreset(pendingPreset)"
    />

    <div v-if="props.presets.length" v-show="activeStudioPane === 'setup'" class="ds-panel p-4">
      <StudioChoices label="Modelos base" :count="props.presets.length">
        <li
          v-for="preset in props.presets"
          :key="preset.slug"
        >
          <button
            type="button"
            class="min-h-36 w-full rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-raised)] p-4 text-left transition hover:border-[rgb(var(--primary-300-rgb))] hover:bg-[var(--ds-panel-subtle)] focus:outline-none focus:ring-2 focus:ring-[var(--ds-focus)]"
            @click="applyBaseModelPreset(preset)"
          >
            <div class="flex items-start justify-between gap-3">
              <div>
                <div class="text-sm font-bold text-[var(--ds-text)]">{{ preset.name }}</div>
                <div class="mt-1 text-xs font-bold uppercase text-[var(--ds-text-soft)]">{{ studioTypeLabel(preset.category) }}</div>
              </div>
              <span class="rounded-full bg-[rgb(var(--accent-50-rgb))] px-2 py-1 text-xs font-black text-[rgb(var(--primary-900-rgb))] dark:bg-[rgb(var(--accent-300-rgb)/0.14)] dark:text-[rgb(var(--accent-200-rgb))]">
                Usar
              </span>
            </div>
            <p class="mt-3 text-sm leading-6 text-[var(--ds-text-muted)]">{{ preset.description }}</p>
          </button>
        </li>
      </StudioChoices>
    </div>

    <div
      :hidden="activeStudioPane === 'preview'"
      class="grid gap-8 xl:grid-cols-1"
    >
      <section v-show="activeStudioPane !== 'pdf'" class="space-y-6">
        <div v-show="activeStudioPane === 'setup'" class="space-y-5">
          <div class="grid gap-5 xl:grid-cols-[minmax(0,1.35fr)_minmax(310px,0.65fr)]">
            <section class="studio-output-panel">
              <div class="studio-output-eyebrow">Identidade do modelo</div>
              <h2 class="studio-output-title">Dados do modelo</h2>
              <p class="studio-output-description">O tipo de documento determina as variáveis disponíveis.</p>
              <div class="mt-6 grid gap-4 md:grid-cols-2">
                <label class="studio-setup-field">Nome do modelo
                  <BaseInput v-model="props.form.name" type="text" placeholder="Ex.: Relatório analítico de rotina" />
                  <span v-if="props.form.errors.name" class="studio-setup-field__error">{{ props.form.errors.name }}</span>
                </label>
                <label class="studio-setup-field">Tipo documental
                  <BaseSelect v-model="props.form.studio_type" @change="emit('update:studio-type', props.form.studio_type)">
                    <option value="analysis">Relatório analítico</option>
                    <option value="executive">Relatório executivo</option>
                    <option value="export_certificate">Certificado de exportação</option>
                    <option value="import_certificate">Certificado de importação</option>
                    <option value="quote">Proforma / orçamento</option>
                    <option value="invoice">Factura</option>
                    <option value="receipt">Recibo</option>
                    <option value="credit_note">Nota de crédito</option>
                    <option value="proposal">Proposta</option>
                    <option value="custom">Documento livre (carta, declaração, impresso)</option>
                  </BaseSelect>
                </label>
                <label class="studio-setup-field md:col-span-2">Descrição operacional
                  <textarea v-model="props.form.description" rows="4" placeholder="Explique quando este modelo deve ser utilizado e que decisões suporta." />
                </label>
              </div>
            </section>

            <aside class="studio-lifecycle-card">
              <div class="studio-output-eyebrow">Ciclo de vida</div>
              <h3 class="mt-2 text-lg font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">Disponibilidade do modelo</h3>
              <div class="mt-5 space-y-2">
                <button
                  v-for="option in studioStatusOptions"
                  :key="`studio-status-${option.value}`"
                  type="button"
                  class="studio-lifecycle-option"
                  :aria-pressed="props.form.status === option.value"
                  :class="{ 'studio-lifecycle-option--active': props.form.status === option.value }"
                  @click="props.form.status = option.value"
                >
                  <span class="studio-lifecycle-option__mark" />
                  <span>
                    <span class="block text-sm font-black">{{ option.label }}</span>
                    <span class="mt-1 block text-xs font-medium leading-5">{{ option.description }}</span>
                  </span>
                </button>
              </div>
              <label class="studio-default-toggle mt-4">
                <CheckboxInput v-model="props.form.is_default" type="checkbox" class="ds-checkbox" />
                <span>
                  <span class="block text-sm font-black">Modelo padrão</span>
                  <span class="mt-1 block text-xs font-medium leading-5">Pré-seleccionar para novos {{ studioLabels.plural }}.</span>
                </span>
              </label>
            </aside>
          </div>

          <section class="studio-output-panel">
            <div class="studio-output-panel__heading">
              <div>
                <div class="studio-output-eyebrow">Direcção visual</div>
                <h3 class="studio-output-title">Tema do documento</h3>
                <p class="studio-output-description">{{ selectedThemePreset.description }}</p>
              </div>
              <span class="studio-theme-badge">{{ selectedThemePreset.badge }}</span>
            </div>
            <div class="mt-6 grid gap-4 lg:grid-cols-4">
              <button
                v-for="option in themePresetOptions"
                :key="`studio-theme-${option.value}`"
                type="button"
                class="studio-theme-card"
                :class="{ 'studio-theme-card--active': props.form.theme_preset === option.value }"
                @click="applyThemePreset(option.value)"
              >
                <span class="studio-theme-card__specimen">
                  <span class="studio-theme-card__accent" :class="themeCatalog[option.value].accent" />
                  <span class="studio-theme-card__line studio-theme-card__line--strong" />
                  <span class="studio-theme-card__line" />
                  <span class="studio-theme-card__table">
                    <span /><span /><span />
                  </span>
                </span>
                <span class="mt-4 block text-sm font-black">{{ option.label }}</span>
                <span class="mt-2 block text-xs font-medium leading-5">{{ themeCatalog[option.value].description }}</span>
              </button>
            </div>
          </section>

          <section class="studio-output-panel">
            <div class="studio-output-panel__heading">
              <div>
                <div class="studio-output-eyebrow">Estratégia de saída</div>
                <h3 class="studio-output-title">Motor de renderização</h3>
                <p class="studio-output-description">Escolha o motor de acordo com a complexidade visual. Esta decisão pode ser refinada novamente antes da emissão.</p>
              </div>
              <button type="button" class="studio-output-action" @click="activeStudioPane = 'pdf'; pdfWorkspaceSection = 'output'">Configurar saída</button>
            </div>
            <div class="mt-6 grid gap-4 lg:grid-cols-3">
              <button
                v-for="option in rendererOptions.filter((renderer) => renderer.value !== 'canva')"
                :key="`setup-renderer-${option.value}`"
                type="button"
                class="studio-renderer-card"
                :aria-pressed="props.form.renderer === option.value"
                :class="{ 'studio-renderer-card--active': props.form.renderer === option.value }"
                :disabled="!option.available"
                @click="props.form.renderer = option.value"
              >
                <span class="flex items-start justify-between gap-4">
                  <span>
                    <span class="block text-sm font-black">{{ option.label }}</span>
                    <span class="mt-2 block text-xs font-medium leading-5">{{ option.description }}</span>
                  </span>
                  <span class="studio-renderer-card__badge">{{ option.badge }}</span>
                </span>
              </button>
            </div>
            <p v-if="props.form.errors.renderer" class="mt-3 text-xs font-black text-rose-600 dark:text-rose-300">{{ props.form.errors.renderer }}</p>
            <details class="studio-advanced-panel mt-5">
              <summary>Referência externa e diagnóstico técnico</summary>
              <div class="mt-4 grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(280px,0.7fr)]">
                <label class="studio-code-field">Referência externa de design
                  <BaseInput v-model="props.form.canva_design_url" type="url" placeholder="https://www.canva.com/design/..." />
                </label>
                <div class="rounded-[1.2rem] border border-[var(--ds-border)] bg-[var(--ds-panel-raised)] p-4 text-xs font-medium leading-5 text-[var(--ds-text-muted)] dark:border-[var(--ds-border-strong)] dark:bg-[var(--ds-canvas)] dark:text-[var(--ds-text-muted)]">
                  <div class="font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ selectedRendererOption.label }} · {{ selectedRendererOption.badge }}</div>
                  <p class="mt-2">{{ selectedRendererOption.description }}</p>
                  <p v-if="selectedRendererOption.value === 'chrome' && selectedRendererOption.binaryPath" class="mt-2 font-mono text-xs">Chrome: {{ selectedRendererOption.binaryPath }}</p>
                </div>
              </div>
            </details>
          </section>
        </div>

        <div v-show="activeStudioPane === 'compose'" class="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900/80">
          <div class="mb-4 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <div>
              <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Conteúdo do documento</h2>
            </div>
            <div class="inline-flex items-center gap-2 rounded-full bg-primary-50 px-3 py-1 text-xs font-semibold text-primary-700 dark:bg-primary-900/20 dark:text-primary-300">
              <SparklesIcon class="h-4 w-4" />
              {{ studioLabels.badge }}
            </div>
          </div>

          <div class="min-h-96">
            <KeepAlive>
              <DocumentEditor v-if="activeStudioPane === 'compose'" v-model="props.layoutSchema.body_html" />
            </KeepAlive>
          </div>
          <p v-if="props.form.errors.layout_schema" class="mt-2 text-xs text-red-600 dark:text-red-400">{{ props.form.errors.layout_schema }}</p>
        </div>

        <div v-show="activeStudioPane === 'compose'" class="composition">
          <div class="composition-heading">
            <div>
              <h2 class="text-xl font-bold">Composição da página</h2>
              <p class="mt-1 text-sm text-[var(--pl-muted)]">Escolha onde colocar os novos objectos e ajuste a posição na página.</p>
            </div>
            <label>Destino
              <BaseSelect v-model="snippetTarget" class="studio-inspector-select">
                <option v-for="option in snippetTargetOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </BaseSelect>
            </label>
          </div>

          <div class="workspace">
            <div class="editor-grid">
              <aside class="editor-library" aria-label="Objectos e multimédia">
                <div class="editor-tabs">
                  <button type="button" :aria-pressed="editorRailMode === 'layers'" @click="editorRailMode = 'layers'">Objectos</button>
                  <button type="button" :aria-pressed="editorRailMode === 'assets'" @click="editorRailMode = 'assets'">Multimédia</button>
                </div>
                <StudioBlockList v-show="editorRailMode === 'layers'" :canvas="canvas" :scopes="canvasContentScopeOptions" :kind-label="blockKindLabel" />

                <div v-show="editorRailMode === 'assets'" class="mt-4 space-y-4">
                  <StudioImageUpload v-if="media.limits" :limits="media.limits" :busy="media.busy"
                    label="Carregar e aplicar ao fundo"
                    @files="media.send($event, asset => applyAssetToDocumentBackground(mediaAssetDocumentUrl(asset)))" />

                  <button
                    type="button"
                    @click="media.open('document-background')"
                    class="inline-flex w-full items-center justify-center gap-2 rounded-2xl border border-primary-200 bg-primary-50 px-4 py-3 text-sm font-semibold text-primary-900 transition hover:bg-primary-100 dark:border-primary-900/50 dark:bg-primary-950/30 dark:text-primary-100"
                  >
                    <PaintBrushIcon class="h-4 w-4" />
                    {{ studioCopy('background_upload.choose_from_gallery') }}
                  </button>

                  <button
                    type="button"
                    @click="media.open('new-canvas-block', 'image_url', { blockKind: 'image' })"
                    class="inline-flex w-full items-center justify-center gap-2 rounded-2xl bg-primary-900 px-4 py-3 text-sm font-semibold text-white transition hover:bg-primary-800 dark:bg-primary-600 dark:hover:bg-primary-500"
                  >
                    <PhotoIcon class="h-4 w-4" />
                    Criar camada com multimédia
                  </button>

                  <div v-if="media.library.length" class="grid gap-3">
                    <div
                      v-for="asset in media.library.slice(0, 6)"
                      :key="`editor-asset-${asset.id}`"
                      class="overflow-hidden rounded-2xl border border-slate-200 bg-white text-left transition hover:-translate-y-0.5 hover:border-primary-300 dark:border-slate-800 dark:bg-slate-900"
                    >
                      <div class="flex h-24 items-center justify-center bg-slate-100 dark:bg-slate-950">
                        <img loading="lazy" :src="asset.url" :alt="asset.label" class="h-full w-full object-contain p-2" />
                      </div>
                      <div class="px-3 py-2 text-sm font-semibold [overflow-wrap:anywhere]">{{ asset.label }}</div>
                      <div class="flex flex-wrap gap-1 px-2 pb-2" role="group" :aria-label="asset.label">
                        <button type="button" class="ds-button ds-button-secondary" :disabled="media.busy"
                          @click="media.choose(asset, image => applyAssetToDocumentBackground(mediaAssetDocumentUrl(image)))">Fundo</button>
                        <button type="button" class="ds-button ds-button-secondary" :disabled="media.busy"
                          @click="media.choose(asset, image => addMediaCanvasBlockFromAsset(image))">Camada</button>
                        <button type="button" class="ds-button ds-button-secondary" :disabled="!selectedCanvasBlock || media.busy"
                          @click="applyRecentImage(asset)">Bloco</button>
                      </div>
                    </div>
                  </div>
                </div>
              </aside>

              <section class="editor-stage" aria-label="Página em edição">
                <div class="mx-auto flex min-w-0 max-w-6xl flex-col gap-3">
                  <div class="studio-canvas-toolbar">
                    <div class="stage-info">
                      <strong>{{ previewPageSummary }}</strong>
                      <span>{{ visibleCanvasBlocks.length }} {{ visibleCanvasBlocks.length === 1 ? 'objecto visível' : 'objectos visíveis' }}</span>
                    </div>
                    <div class="stage-controls">
                      <StudioToolbox label="Adicionar">
                        <button type="button" @click="addTextCanvasBlock">
                          <SparklesIcon class="h-4 w-4" />
                          Texto
                        </button>
                        <button type="button" @click="addCalloutCanvasBlock">
                          <RectangleGroupIcon class="h-4 w-4" />
                          Destaque
                        </button>
                        <button type="button" @click="canvas.insert('image', mediaAssetUrl || '')">
                          <PhotoIcon class="h-4 w-4" />
                          Imagem
                        </button>
                        <button type="button" @click="canvas.insert('lab')">
                          <DocumentDuplicateIcon class="h-4 w-4" />
                          Assinatura
                        </button>
                        <button type="button" @click="canvas.insert('stamp')">
                          <PaintBrushIcon class="h-4 w-4" />
                          Carimbo
                        </button>
                        <button type="button" @click="canvas.insert('qr_code')">
                          <RectangleGroupIcon class="h-4 w-4" />
                          Código QR
                        </button>
                      </StudioToolbox>

                      <StudioToolbox label="Vista" :view="view" />
                      <label class="stage-zoom">
                        <span class="sr-only">Ampliação da página</span>
                        <BaseSelect v-model.number="canvasZoom" class="studio-toolbar-select">
                          <option v-for="option in canvasZoomOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                      </label>
                      <div v-if="previewPages.length > 1" class="studio-toolbar-group">
                        <button type="button" class="studio-toolbar-icon-button" aria-label="Página anterior"
                          :disabled="currentPreviewPage <= 1" @click="stepPreviewPage(-1)"><ChevronLeft /></button>
                        <span>{{ currentPreviewPage }}/{{ previewPages.length }}</span>
                        <button type="button" class="studio-toolbar-icon-button" aria-label="Página seguinte"
                          :disabled="currentPreviewPage >= previewPages.length" @click="stepPreviewPage(1)"><ChevronRight /></button>
                      </div>
                    </div>
                  </div>

                  <div v-if="selectedCanvasBlock" class="studio-context-bar">
                    <div class="stage-info">
                      <strong>{{ selectedCanvasBlock.title || 'Objecto sem título' }}</strong>
                      <span v-if="canvas.inline">Antes do texto</span>
                      <span v-else>{{ blockSurfaceLabel(selectedCanvasBlock.surface) }} · {{ Number(selectedCanvasBlock.x || 0).toLocaleString('pt-AO', { maximumFractionDigits: 1 }) }}% × {{ Number(selectedCanvasBlock.y || 0).toLocaleString('pt-AO', { maximumFractionDigits: 1 }) }}%</span>
                    </div>
                    <div class="stage-actions">
                      <button type="button" class="studio-context-action" :title="selectedCanvasBlock.is_hidden ? 'Mostrar objecto' : 'Ocultar objecto'" @click="selectedCanvasBlock.is_hidden = !selectedCanvasBlock.is_hidden">
                        <EyeIcon v-if="selectedCanvasBlock.is_hidden" class="h-4 w-4" />
                        <EyeSlashIcon v-else class="h-4 w-4" />
                      </button>
                      <button type="button" class="studio-context-action" :title="selectedCanvasBlock.is_locked ? 'Desbloquear objecto' : 'Bloquear objecto'" @click="selectedCanvasBlock.is_locked = !selectedCanvasBlock.is_locked">
                        <LockClosedIcon v-if="selectedCanvasBlock.is_locked" class="h-4 w-4" />
                        <LockOpenIcon v-else class="h-4 w-4" />
                      </button>
                      <button type="button" class="studio-context-action" title="Enviar uma posição para trás" @click="canvas.layer(-1)"><ArrowDown aria-hidden="true" /></button>
                      <button type="button" class="studio-context-action" title="Trazer uma posição para a frente" @click="canvas.layer(1)"><ArrowUp aria-hidden="true" /></button>
                      <button type="button" class="studio-context-action" title="Duplicar objecto" @click="canvas.duplicate(selectedCanvasBlock)">
                        <DocumentDuplicateIcon class="h-4 w-4" />
                      </button>
                      <button type="button" class="studio-context-action studio-context-action--danger" title="Apagar objecto" @click="canvas.remove(selectedCanvasBlock.id)">
                        <TrashIcon class="h-4 w-4" />
                      </button>
                    </div>
                  </div>

                  <StudioPaper v-bind="paperOptions" :page="editorCanvasPage" :segments="previewSegments"
                    :zoom="canvasZoom" :rulers="view.show_canvas_rulers"
                    @measured="recordFlowBreaks('editor', $event)" />
                </div>
              </section>

              <aside class="editor-inspector" aria-label="Propriedades do documento e do objecto">
                <div class="rounded-3xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-950/60">
                  <div class="text-xs font-black uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400">Documento</div>
                  <label class="mt-4 block text-sm font-semibold text-slate-800 dark:text-slate-200">Fonte editorial
                    <BaseSelect v-model="props.layoutSchema.document_font_family" class="studio-inspector-select">
                      <option v-for="option in studioFontOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </BaseSelect>
                  </label>
                  <p class="mt-2 text-xs leading-5 text-slate-500 dark:text-slate-400">
                    {{ studioFontOptions.find((option) => option.value === documentFontFamily)?.description || 'Fonte usada na pré-visualização e persistida no CSS do PDF.' }}
                  </p>
                  <div class="mt-4 rounded-2xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-bold uppercase tracking-[0.16em] text-slate-500 dark:text-slate-400">Fundo activo</div>
                    <div class="mt-2 truncate text-xs font-semibold text-slate-700 dark:text-slate-300">{{ props.layoutSchema.background_image_path || 'Nenhum fundo definido' }}</div>
                    <StudioImageFocus v-if="props.layoutSchema.background_image_path" v-model="props.layoutSchema.background_position"
                      :source="props.layoutSchema.background_image_path" :fit="props.layoutSchema.background_size || 'cover'" alt="Fundo do documento" class="mt-3" />
                  </div>
                  <div class="mt-4 grid gap-3">
                    <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Ajuste
                      <BaseSelect v-model="props.layoutSchema.background_size" class="studio-inspector-select studio-inspector-select--compact">
                        <option v-for="option in backgroundFitOptions" :key="`inspector-fit-${option.value}`" :value="option.value">{{ option.label }}</option>
                      </BaseSelect>
                    </label>
                    <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Posição
                      <BaseSelect v-model="props.layoutSchema.background_position" class="studio-inspector-select studio-inspector-select--compact">
                        <option v-if="props.layoutSchema.background_position?.includes('%') && !backgroundPositionOptions.some(option => option.value === props.layoutSchema.background_position)" :value="props.layoutSchema.background_position">Personalizada ({{ props.layoutSchema.background_position }})</option>
                        <option v-for="option in backgroundPositionOptions" :key="`inspector-position-${option.value}`" :value="option.value">{{ option.label }}</option>
                      </BaseSelect>
                    </label>

                    <button
                      v-if="props.layoutSchema.background_image_path"
                      type="button"
                      class="rounded-2xl border border-red-200 px-4 py-3 text-sm font-semibold text-red-700 transition hover:bg-red-50 dark:border-red-900/50 dark:text-red-300 dark:hover:bg-red-950/30"
                      @click="props.layoutSchema.background_image_path = ''; mediaAssetUrl = ''"
                    >
                      Remover fundo
                    </button>
                  </div>
                </div>

                <div class="mt-4 rounded-3xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-950/60">
                  <div class="text-xs font-black uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400">Inspector</div>
                  <div v-if="selectedCanvasBlock" class="mt-4 space-y-3">
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900">
                      <BaseInput
                        v-model="selectedCanvasBlock.title"
                        aria-label="Título do objecto"
                        type="text"
                        class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm font-black text-slate-950 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-950 dark:text-white"
                      />
                      <div class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ blockSurfaceLabel(selectedCanvasBlock.surface) }} · {{ selectedCanvasBlockKindLabel }}</div>
                    </div>
                    <div class="editor-tabs">
                        <button v-for="mode in editorInspectorModes" :key="mode.value" type="button"
                          :aria-pressed="editorInspectorMode === mode.value" @click="editorInspectorMode = mode.value">
                          {{ mode.label }}
                        </button>
                      </div>
                    <div :hidden="editorInspectorMode !== 'layout'" class="grid grid-cols-2 gap-2 text-xs">
                      <label v-if="selectedCanvasBlock.block_kind === 'chart_snapshot' && selectedCanvasBlock.surface === 'content'"
                        class="col-span-full flex items-center gap-2">
                        <CheckboxInput v-model="selectedCanvasBlock.flow_with_text" /> Reservar espaço antes do texto
                      </label>
                      <button type="button" @click="canvas.arrange('left')" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">Esquerda</button>
                      <button type="button" @click="canvas.arrange('center')" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">Centro</button>
                      <button type="button" @click="canvas.arrange('full')" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">Largura total</button>
                      <button type="button" @click="selectedCanvasBlock.is_locked = !selectedCanvasBlock.is_locked" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">{{ selectedCanvasBlock.is_locked ? 'Desbloquear' : 'Bloquear' }}</button>
                      <button type="button" @click="selectedCanvasBlock.is_hidden = !selectedCanvasBlock.is_hidden" class="inline-flex items-center justify-center gap-2 rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">
                        <EyeIcon v-if="selectedCanvasBlock.is_hidden" class="h-4 w-4" />
                        <EyeSlashIcon v-else class="h-4 w-4" />
                        {{ selectedCanvasBlock.is_hidden ? 'Mostrar' : 'Ocultar' }}
                      </button>
                      <button type="button" @click="canvas.layer(-1)" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">Atrás</button>
                      <button type="button" @click="canvas.layer(1)" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">À frente</button>
                      <button type="button" @click="canvas.duplicate(selectedCanvasBlock)" class="rounded-2xl border border-slate-200 px-3 py-2 font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-900">Duplicar</button>
                      <button type="button" @click="canvas.remove(selectedCanvasBlock.id)" class="rounded-2xl border border-red-200 px-3 py-2 font-semibold text-red-700 transition hover:bg-red-50 dark:border-red-900/50 dark:text-red-300 dark:hover:bg-red-950/30">Apagar</button>
                    </div>
                    <details :hidden="editorInspectorMode !== 'layout'" class="studio-advanced-panel">
                      <summary>Medidas exactas</summary>
                      <div class="mt-3 grid grid-cols-2 gap-2">
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">X
                          <BaseInput v-model.number="selectedCanvasBlock.x" type="number" min="0" max="100" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Y
                          <BaseInput :disabled="canvas.inline" v-model.number="selectedCanvasBlock.y" type="number" min="0" max="100" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Largura
                          <BaseInput v-model.number="selectedCanvasBlock.width" type="number" min="1" max="100" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Altura
                          <BaseInput v-model.number="selectedCanvasBlock.min_height" type="number" min="0" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                      </div>
                    </details>
                    <div v-if="['image', 'stamp'].includes(selectedCanvasBlock.block_kind)" v-show="editorInspectorMode === 'media'" class="rounded-2xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-900">
                      <div class="text-xs font-bold uppercase tracking-[0.16em] text-slate-500 dark:text-slate-400">Imagem / recorte</div>
                      <div class="mt-3 grid gap-2">
                        <BaseSelect v-model="selectedCanvasBlock.image_fit" class="studio-inspector-select studio-inspector-select--compact">
                          <option v-for="option in backgroundFitOptions" :key="`selected-image-fit-${option.value}`" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                        <BaseSelect v-model="selectedCanvasBlock.image_position" class="studio-inspector-select studio-inspector-select--compact">
                          <option v-if="selectedCanvasBlock.image_position?.includes('%') && !imagePositionOptions.some(option => option.value === selectedCanvasBlock.image_position)" :value="selectedCanvasBlock.image_position">Personalizada ({{ selectedCanvasBlock.image_position }})</option>
                          <option v-for="option in imagePositionOptions" :key="`selected-image-position-${option.value}`" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                      </div>
                      <StudioImageFocus v-if="selectedCanvasBlock.image_url" :key="selectedCanvasBlock.id + '-image'"
                        v-model="selectedCanvasBlock.image_position" :source="selectedCanvasBlock.image_url"
                        :fit="selectedCanvasBlock.image_fit" :alt="selectedCanvasBlock.image_alt || selectedCanvasBlock.title || 'Imagem'" />
                      <StudioImageFocus v-else-if="selectedCanvasBlock.background_image" :key="selectedCanvasBlock.id + '-background'"
                        v-model="selectedCanvasBlock.background_image_position" :source="selectedCanvasBlock.background_image"
                        :fit="selectedCanvasBlock.background_image_fit || 'cover'" alt="Fundo do bloco" />
                    </div>
                    <button v-show="editorInspectorMode === 'media'" type="button" @click="openSelectedBlockMediaPicker()" class="studio-media-picker-button studio-media-picker-button--wide">
                      <PhotoIcon class="h-4 w-4" />
                      Aplicar multimédia ao bloco
                    </button>

                    <div :hidden="editorInspectorMode !== 'layout'" class="grid grid-cols-2 gap-2">
                      <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Tipo
                        <BaseSelect v-model="selectedCanvasBlock.block_kind" class="studio-inspector-select studio-inspector-select--compact">
                          <option v-for="option in blockKindOptions" :key="`inspector-kind-${option.value}`" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                      </label>
                      <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Superfície
                        <BaseSelect v-model="selectedCanvasBlock.surface" class="studio-inspector-select studio-inspector-select--compact">
                          <option v-for="option in canvasSurfaceOptions" :key="`inspector-surface-${option.value}`" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                      </label>
                      <label v-if="selectedCanvasBlock.surface === 'content'" class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Âmbito
                        <BaseSelect v-model="selectedCanvasBlock.page_scope" class="studio-inspector-select studio-inspector-select--compact">
                          <option v-for="option in canvasContentScopeOptions" :key="`inspector-scope-${option.value}`" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                      </label>
                      <label v-if="selectedCanvasBlock.surface === 'content' && selectedCanvasBlock.page_scope === 'specific'" class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Página
                        <BaseInput v-model.number="selectedCanvasBlock.page_number" type="number" min="1" max="999" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                      </label>
                    </div>

                    <div v-show="editorInspectorMode === 'style'" class="space-y-3">
                      <div class="grid grid-cols-2 gap-2">
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Padding
                          <BaseInput v-model.number="selectedCanvasBlock.padding" type="number" min="0" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Raio
                          <BaseInput v-model.number="selectedCanvasBlock.border_radius" type="number" min="0" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Borda
                          <BaseInput v-model.number="selectedCanvasBlock.border_width" type="number" min="0" max="40" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Opacidade
                          <BaseInput v-model.number="selectedCanvasBlock.opacity" type="number" min="0.05" max="1" step="0.05" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                      </div>
                      <label class="block text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Cor de fundo
                        <div class="mt-1 flex gap-2">
                          <ColorInput :value="colorInputValue(selectedCanvasBlock.background_color, '#ffffff')" type="color" @input="setSelectedBlockColor('background_color', $event.target.value)" class="h-11 w-12 rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
                          <BaseInput v-model="selectedCanvasBlock.background_color" type="text" placeholder="#ffffff ou rgba(...)" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </div>
                      </label>
                      <label class="block text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Cor do texto
                        <div class="mt-1 flex gap-2">
                          <ColorInput :value="colorInputValue(selectedCanvasBlock.text_color, '#0f172a')" type="color" @input="setSelectedBlockColor('text_color', $event.target.value)" class="h-11 w-12 rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
                          <BaseInput v-model="selectedCanvasBlock.text_color" type="text" placeholder="#0f172a" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </div>
                      </label>
                      <label class="block text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Cor da borda
                        <div class="mt-1 flex gap-2">
                          <ColorInput :value="colorInputValue(selectedCanvasBlock.border_color, '#94a3b8')" type="color" @input="setSelectedBlockColor('border_color', $event.target.value)" class="h-11 w-12 rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
                          <BaseInput v-model="selectedCanvasBlock.border_color" type="text" placeholder="#94a3b8 ou rgba(...)" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </div>
                      </label>
                      <div class="grid grid-cols-2 gap-2">
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Texto
                          <BaseInput v-model.number="selectedCanvasBlock.font_size" type="number" min="8" max="72" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                        <label class="text-xs font-bold uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">Entrelinha
                          <BaseInput v-model.number="selectedCanvasBlock.line_height" type="number" min="0.8" max="3" step="0.1" class="mt-1 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        </label>
                      </div>
                    </div>

                    <div v-show="editorInspectorMode === 'content'" class="space-y-3">
                      <textarea
                        v-if="selectedCanvasBlock.block_kind === 'rich_text'"
                        v-model="selectedCanvasBlock.content_html"
                        rows="8"
                        class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-3 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
                        placeholder="<p>Conteúdo do bloco...</p>"
                      />
                      <div v-if="selectedCanvasBlock.block_kind === 'qr_code'" class="space-y-2">
                        <textarea v-model="selectedCanvasBlock.qr_content" rows="4" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-3 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" placeholder="{{document_code}} · {{customer_name}}" />
                        <BaseInput v-model="selectedCanvasBlock.qr_label" type="text" placeholder="Legenda do QR" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        <div class="grid grid-cols-2 gap-2">
                          <label class="text-xs font-bold uppercase tracking-[0.12em] text-slate-500 dark:text-slate-400">QR
                            <ColorInput :value="colorInputValue(selectedCanvasBlock.qr_foreground_color, '#0f172a')" type="color" @input="setSelectedBlockColor('qr_foreground_color', $event.target.value)" class="mt-1 h-10 w-full rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
                          </label>
                          <label class="text-xs font-bold uppercase tracking-[0.12em] text-slate-500 dark:text-slate-400">Fundo
                            <ColorInput :value="colorInputValue(selectedCanvasBlock.qr_background_color, '#ffffff')" type="color" @input="setSelectedBlockColor('qr_background_color', $event.target.value)" class="mt-1 h-10 w-full rounded-2xl border border-slate-300 bg-white p-1 dark:border-slate-700 dark:bg-slate-900" />
                          </label>
                        </div>
                      </div>
                      <div v-if="selectedCanvasBlock.block_kind === 'signature'" class="space-y-2">
                        <BaseInput v-model="selectedCanvasBlock.signature_label" type="text" placeholder="Legenda da assinatura" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        <BaseInput v-model="selectedCanvasBlock.signature_name" type="text" placeholder="Nome / variável" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        <BaseInput v-model="selectedCanvasBlock.signature_title" type="text" placeholder="Cargo / função" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                      </div>
                      <div v-if="selectedCanvasBlock.block_kind === 'chart_snapshot'" class="space-y-2">
                        <BaseInput v-model="selectedCanvasBlock.chart_title" type="text" placeholder="Título do gráfico" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" />
                        <BaseSelect v-model="selectedCanvasBlock.chart_type" class="studio-inspector-select studio-inspector-select--compact">
                          <option v-for="option in chartTypeOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </BaseSelect>
                        <textarea v-model="selectedCanvasBlock.chart_labels" rows="3" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-3 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" placeholder="Recepção, Validação, Emissão" />
                        <textarea v-model="selectedCanvasBlock.chart_values" rows="3" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-3 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" placeholder="18, 12, 9" />
                        <textarea v-model="selectedCanvasBlock.chart_caption" rows="3" class="block w-full rounded-2xl border border-slate-300 bg-white px-3 py-3 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" placeholder="Legenda ou leitura executiva do gráfico" />
                        <details class="studio-advanced-panel">
                          <summary>SVG avançado do gráfico</summary>
                          <textarea v-model="selectedCanvasBlock.chart_svg" rows="5" class="mt-3 block w-full rounded-2xl border border-slate-300 bg-white px-3 py-3 font-mono text-xs text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100" placeholder="Cole aqui um SVG exportado do ApexCharts" />
                        </details>
                      </div>
                    </div>

                    <div v-show="editorInspectorMode === 'media'" class="space-y-3">
                      <button type="button" @click="openSelectedBlockMediaPicker()" class="studio-media-picker-button studio-media-picker-button--wide">
                        <PhotoIcon class="h-4 w-4" />
                        Aplicar {{ mediaFieldLabel(selectedBlockDefaultMediaField()) }}
                      </button>
                      <button type="button" @click="openSelectedBlockMediaPicker('background_image')" class="studio-media-picker-button studio-media-picker-button--wide studio-media-picker-button--secondary">
                        <PaintBrushIcon class="h-4 w-4" />
                        Aplicar fundo ao bloco
                      </button>
                      <div v-if="selectedCanvasBlock.image_url || selectedCanvasBlock.signature_image || selectedCanvasBlock.chart_image_url || selectedCanvasBlock.background_image" class="grid grid-cols-2 gap-2">
                        <div v-if="selectedCanvasBlock.image_url" class="overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-900">
                          <img :src="selectedCanvasBlock.image_url" alt="Imagem principal" class="h-28 w-full object-contain p-2" />
                        </div>
                        <div v-if="selectedCanvasBlock.signature_image" class="overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-900">
                          <img :src="selectedCanvasBlock.signature_image" alt="Assinatura" class="h-28 w-full object-contain p-2" />
                        </div>
                        <div v-if="selectedCanvasBlock.chart_image_url" class="overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-900">
                          <img :src="selectedCanvasBlock.chart_image_url" alt="Gráfico" class="h-28 w-full object-contain p-2" />
                        </div>
                        <div v-if="selectedCanvasBlock.background_image" class="overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-900">
                          <img :src="selectedCanvasBlock.background_image" alt="Fundo do bloco" class="h-28 w-full object-contain p-2" />
                        </div>
                      </div>
                      <details class="studio-advanced-panel">
                        <summary>Origem avançada da multimédia</summary>
                        <div class="mt-3 space-y-2">
                          <StudioImageSource v-model="selectedCanvasBlock.image_url" label="Imagem principal" />
                          <StudioImageSource v-model="selectedCanvasBlock.background_image" label="Imagem de fundo do bloco" />
                        </div>
                      </details>
                    </div>
                  </div>
                  <p v-else class="mt-4 text-sm leading-6 text-slate-500 dark:text-slate-400">Seleccione um objecto na área de desenho ou na lista para editar posição, multimédia, assinatura e aparência.</p>
                </div>
              </aside>
            </div>
          </div>

          <details class="studio-composition-drawer mt-6" @toggle="syncAdvancedCompositionState">
            <summary>
              <span class="min-w-0">
                <span class="studio-composition-drawer__eyebrow">{{ studioCopy('advanced_composition.eyebrow', {}, 'Ferramentas avançadas') }}</span>
                <span class="studio-composition-drawer__title">{{ studioCopy('advanced_composition.title', {}, 'Biblioteca, variáveis e edição técnica') }}</span>
                <span class="studio-composition-drawer__description">
                  {{ studioCopy('advanced_composition.description', {}, 'Use esta área apenas quando precisar de snippets HTML, variáveis rápidas ou ajustes técnicos fora do canvas principal.') }}
                </span>
              </span>
              <span class="studio-composition-drawer__action">
                {{ advancedCompositionOpen ? studioCopy('advanced_composition.close', {}, 'Fechar') : studioCopy('advanced_composition.action', {}, 'Abrir') }}
              </span>
            </summary>

            <div class="studio-composition-drawer__content">
          <StudioBlockLibrary v-model="mediaAssetUrl" :canvas="canvas" :media="media" :snippets="snippetLibrary"
            :surface="snippetTarget" :variables="translatedPlaceholders" @background="applyBackgroundImage" />

          <div v-if="isCustomDocument" class="mt-6 rounded-3xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-950/50">
            <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
              <div>
                <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">Campos do documento</h3>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">
                  Cada campo é preenchido por quem emite o documento e aparece no texto onde estiver o seu marcador, por exemplo <code>{recipient}</code>.
                </p>
              </div>
              <button type="button" class="ds-button ds-button-secondary shrink-0" :disabled="customFields.length >= 40" @click="addCustomField">Adicionar campo</button>
            </div>

            <ul v-if="customFields.length" class="mt-4 space-y-3">
              <li
                v-for="(field, index) in customFields"
                :key="`custom-field-${index}`"
                class="grid gap-3 rounded-2xl border border-slate-200 p-3 dark:border-slate-700 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_9rem_minmax(0,1.4fr)_auto] md:items-end"
              >
                <label class="studio-setup-field">Nome
                  <BaseInput :model-value="field.label" type="text" maxlength="120" @update:model-value="renameCustomField(field, $event)" />
                  <span v-if="customFieldError(index, 'label')" class="studio-setup-field__error">{{ customFieldError(index, 'label') }}</span>
                </label>
                <label class="studio-setup-field">Marcador
                  <BaseInput v-model="field.key" type="text" maxlength="40" class="font-mono" />
                  <span v-if="customFieldError(index, 'key')" class="studio-setup-field__error">{{ customFieldError(index, 'key') }}</span>
                  <span v-else-if="!fieldKeyPattern.test(field.key || '')" class="studio-setup-field__error">Letras minúsculas, números e _; começa por letra.</span>
                </label>
                <label class="studio-setup-field">Tipo
                  <BaseSelect v-model="field.type">
                    <option v-for="type in customFieldTypes" :key="type.value" :value="type.value">{{ type.label }}</option>
                  </BaseSelect>
                </label>
                <label class="studio-setup-field">Exemplo na pré-visualização
                  <BaseInput v-model="field.sample" type="text" maxlength="2000" />
                </label>
                <div class="flex flex-wrap items-center gap-2 pb-1">
                  <label class="flex items-center gap-2 text-xs font-semibold text-slate-600 dark:text-slate-300">
                    <CheckboxInput v-model="field.required" />
                    Obrigatório
                  </label>
                  <button type="button" class="ds-table-action" :disabled="!fieldKeyPattern.test(field.key || '')" :title="`Inserir {${field.key}} no texto`" @click="canvas.append(`{${field.key}}`)">Inserir</button>
                  <button type="button" class="ds-table-action ds-table-action-danger" :title="`Remover ${field.label}`" @click="removeCustomField(index)">Remover</button>
                </div>
              </li>
            </ul>
            <p v-else class="mt-4 text-sm text-slate-600 dark:text-slate-400">Sem campos: o documento é emitido com o texto do modelo tal como está.</p>
          </div>

              <StudioBlockEditor :canvas="canvas" :options="blockOptions" :media="media" :errors="props.form.errors" @invalid-block="activeStudioPane = 'compose'" />
            </div>
          </details>
        </div>
      </section>

      <aside v-show="activeStudioPane === 'pdf'" class="space-y-5">
        <section class="studio-output-command">
          <div class="relative z-10 flex flex-col gap-6 xl:flex-row xl:items-end xl:justify-between">
            <div class="max-w-3xl">
              <div class="text-xs font-black uppercase tracking-[0.24em] text-[rgb(var(--primary-700-rgb))]">Finalização documental</div>
              <h2 class="mt-3 text-2xl font-black tracking-tight text-[var(--ds-text)] sm:text-3xl">Prepare a versão que será emitida</h2>
              <p class="mt-3 max-w-2xl text-sm font-medium leading-6 text-[var(--ds-text-muted)]">
                Estruture superfícies recorrentes, proteja a área útil e seleccione o renderizador adequado antes de guardar ou emitir o PDF.
              </p>
            </div>
            <div class="grid grid-cols-3 gap-2">
              <div class="studio-output-metric">
                <span class="studio-output-metric__value">{{ configuredPdfSurfaceCount }}/3</span>
                <span class="studio-output-metric__label">superfícies</span>
              </div>
              <div class="studio-output-metric">
                <span class="studio-output-metric__value">{{ previewPages.length || 1 }}</span>
                <span class="studio-output-metric__label">páginas</span>
              </div>
              <div class="studio-output-metric">
                <span class="studio-output-metric__value">{{ rendererCssRisks.length }}</span>
                <span class="studio-output-metric__label">riscos CSS</span>
              </div>
            </div>
          </div>
        </section>

        <nav class="studio-pdf-navigation" aria-label="Configuração da saída PDF">
          <button
            v-for="section in pdfWorkspaceSections"
            :key="section.value"
            type="button"
            class="studio-pdf-navigation__item"
            :aria-pressed="pdfWorkspaceSection === section.value"
            :class="{ 'studio-pdf-navigation__item--active': pdfWorkspaceSection === section.value }"
            @click="pdfWorkspaceSection = section.value"
          >
            <span class="studio-pdf-navigation__label">{{ section.label }}</span>
            <span class="studio-pdf-navigation__description">{{ section.description }}</span>
          </button>
        </nav>

        <section v-show="pdfWorkspaceSection === 'surfaces'" class="studio-output-panel">
          <div class="studio-output-panel__heading">
            <div>
              <div class="studio-output-eyebrow">Estrutura multi-página</div>
              <h3 class="studio-output-title">Superfícies que acompanham o documento</h3>
              <p class="studio-output-description">Configure visualmente a abertura, o cabeçalho contínuo e o rodapé. O código fica disponível apenas no modo avançado.</p>
            </div>
            <button type="button" class="studio-output-action" @click="activeStudioPane = 'preview'">
              <EyeIcon class="h-4 w-4" />
              Rever páginas
            </button>
          </div>

          <div class="mt-6 grid gap-4 xl:grid-cols-3">
            <article v-for="surface in pdfSurfaceCards" :key="surface.surface" class="studio-surface-card">
              <div class="studio-surface-card__preview">
                <div class="studio-surface-card__paper">
                  <div
                    class="studio-surface-card__content"
                    :class="surface.surface === 'footer_html' ? 'studio-surface-card__content--footer' : ''"
                    v-html="pdfSurfacePreviewHtml(surface.surface)"
                  />
                </div>
              </div>
              <div class="p-4">
                <div class="flex items-start justify-between gap-3">
                  <div>
                    <h4 class="text-sm font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ surface.label }}</h4>
                    <p class="mt-1 text-xs font-medium leading-5 text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">{{ surface.description }}</p>
                  </div>
                  <span class="studio-surface-status" :class="{ 'studio-surface-status--ready': surface.isConfigured }">
                    {{ surface.isConfigured ? 'Configurado' : 'Em falta' }}
                  </span>
                </div>
                <div class="mt-4 flex items-center justify-between gap-3">
                  <span class="text-xs font-black uppercase tracking-[0.14em] text-[var(--ds-text-muted)] dark:text-[var(--ds-text-soft)]">
                    {{ surface.objectCount }} objecto{{ surface.objectCount === 1 ? '' : 's' }}
                  </span>
                  <button type="button" class="studio-surface-edit" @click="editPdfSurfaceInCanvas(surface.surface, surface.pageNumber)">
                    Editar no canvas
                  </button>
                </div>
              </div>
            </article>
          </div>

          <div class="mt-5 grid gap-5 xl:grid-cols-[minmax(0,1.1fr)_minmax(320px,0.9fr)]">
            <div class="studio-background-card">
              <div class="studio-output-panel__heading">
                <div>
                  <div class="studio-output-eyebrow">Plano de fundo</div>
                  <h4 class="mt-2 text-lg font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">Identidade aplicada à página</h4>
                  <p class="mt-2 text-sm font-medium leading-6 text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">Escolha uma imagem da galeria e controle o enquadramento sem introduzir ligações manualmente.</p>
                </div>
                <button type="button" class="studio-output-action" @click="media.open('document-background')">
                  <PhotoIcon class="h-4 w-4" />
                  Escolher multimédia
                </button>
              </div>
              <div class="mt-5 grid gap-4 md:grid-cols-[220px_minmax(0,1fr)]">
                <div class="studio-background-card__preview">
                  <img
                    v-if="props.layoutSchema.background_image_path"
                    :src="props.layoutSchema.background_image_path"
                    alt="Fundo activo do documento"
                    class="h-full w-full"
                    :style="{ objectFit: mediaObjectFit(props.layoutSchema.background_size || 'cover'), objectPosition: props.layoutSchema.background_position || 'center center' }"
                  />
                  <div v-else class="flex h-full flex-col items-center justify-center gap-2 px-6 text-center">
                    <PhotoIcon class="h-7 w-7 text-[rgb(var(--primary-700-rgb))]" />
                    <span class="text-xs font-black uppercase tracking-[0.16em] text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">Sem fundo aplicado</span>
                  </div>
                </div>
                <div class="grid content-start gap-3 sm:grid-cols-3">
                  <label class="studio-color-field sm:col-span-3">Cor de página
                    <ColorInput :value="colorInputValue(props.layoutSchema.page_background_color, '#fffdf7')" type="color" @input="props.layoutSchema.page_background_color = $event.target.value" />
                  </label>
                  <label class="studio-compact-field">Ajuste
                    <BaseSelect v-model="props.layoutSchema.background_size">
                      <option v-for="option in backgroundFitOptions" :key="`pdf-fit-${option.value}`" :value="option.value">{{ option.label }}</option>
                    </BaseSelect>
                  </label>
                  <label class="studio-compact-field">Posição
                    <BaseSelect v-model="props.layoutSchema.background_position">
                      <option v-if="props.layoutSchema.background_position?.includes('%') && !backgroundPositionOptions.some(option => option.value === props.layoutSchema.background_position)" :value="props.layoutSchema.background_position">Personalizada ({{ props.layoutSchema.background_position }})</option>
                      <option v-for="option in backgroundPositionOptions" :key="`pdf-position-${option.value}`" :value="option.value">{{ option.label }}</option>
                    </BaseSelect>
                  </label>
                  <label class="studio-compact-field">Repetição
                    <BaseSelect v-model="props.layoutSchema.background_repeat">
                      <option v-for="option in backgroundRepeatOptions" :key="`pdf-repeat-${option.value}`" :value="option.value">{{ option.label }}</option>
                    </BaseSelect>
                  </label>
                  <button
                    v-if="props.layoutSchema.background_image_path"
                    type="button"
                    class="studio-danger-action sm:col-span-3"
                    @click="props.layoutSchema.background_image_path = ''; mediaAssetUrl = ''"
                  >
                    Remover fundo
                  </button>
                </div>
              </div>
            </div>

            <div class="studio-background-card">
              <div class="studio-output-eyebrow">Tipografia documental</div>
              <h4 class="mt-2 text-lg font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">Leitura consistente em todas as páginas</h4>
              <label class="studio-compact-field mt-5">Família tipográfica
                <BaseSelect v-model="props.layoutSchema.document_font_family">
                  <option v-for="option in studioFontOptions" :key="`pdf-font-${option.value}`" :value="option.value">{{ option.label }}</option>
                </BaseSelect>
              </label>
              <p class="mt-3 text-xs font-medium leading-5 text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">
                {{ studioFontOptions.find((option) => option.value === documentFontFamily)?.description }}
              </p>
              <div class="mt-5 rounded-[1.25rem] border border-[var(--ds-border)] bg-[var(--ds-panel-raised)] p-4 dark:border-[var(--ds-border-strong)] dark:bg-[var(--ds-canvas)]">
                <div class="text-xs font-black uppercase tracking-[0.18em] text-[rgb(var(--primary-700-rgb))]">Amostra tipográfica</div>
                <div class="mt-3 text-xl font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]" :style="{ fontFamily: documentFontFamily }">Relatório técnico controlado</div>
                <p class="mt-2 text-xs leading-5 text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]" :style="{ fontFamily: documentFontFamily }">Resultado, incerteza, método e decisão apresentados com hierarquia consistente.</p>
              </div>
            </div>
          </div>

          <details class="studio-advanced-panel mt-5">
            <summary>Código e integrações avançadas</summary>
            <div class="mt-4 grid gap-4 xl:grid-cols-2">
              <label class="studio-code-field">Cabeçalho da primeira página
                <textarea v-model="props.layoutSchema.first_page_header_html" rows="6" />
              </label>
              <label class="studio-code-field">Cabeçalho das páginas seguintes
                <textarea v-model="props.layoutSchema.default_header_html" rows="6" />
              </label>
              <label class="studio-code-field">Rodapé
                <textarea v-model="props.layoutSchema.footer_html" rows="6" />
              </label>
              <label class="studio-code-field">CSS adicional
                <textarea v-model="props.layoutSchema.styles_css" rows="6" />
              </label>
              <label class="studio-code-field xl:col-span-2">Ligação directa do fundo
                <StudioImageSource v-model="props.layoutSchema.background_image_path" label="Fundo do documento" @change="syncAssetUrlFromBackground" />
              </label>
              <label class="studio-code-field">Cor de página
                <BaseInput v-model="props.layoutSchema.page_background_color" type="text" placeholder="#fffdf7" />
              </label>
            </div>
          </details>
        </section>

        <section v-show="pdfWorkspaceSection === 'tables'" class="studio-output-panel">
          <div class="studio-output-panel__heading">
            <div>
              <div class="studio-output-eyebrow">Sistema de tabelas</div>
              <h3 class="studio-output-title">Resultados legíveis, mesmo em documentos densos</h3>
              <p class="studio-output-description">Aplique uma predefinição profissional e refine cor, densidade e hierarquia. As alterações são persistidas no CSS do PDF.</p>
            </div>
            <button type="button" class="studio-output-action studio-output-action--primary" @click="syncTableStylesCss">Aplicar ao documento</button>
          </div>
          <div class="mt-6 grid gap-5 xl:grid-cols-[minmax(280px,0.75fr)_minmax(0,1.25fr)]">
            <div class="space-y-3">
              <button
                v-for="preset in tableStylePresets"
                :key="`output-${preset.key}`"
                type="button"
                class="studio-preset-card"
                :class="{ 'studio-preset-card--active': activeTableStylePresetKey === preset.key }"
                @click="applyTableStylePreset(preset)"
              >
                <span class="flex items-center justify-between gap-3">
                  <span class="text-sm font-black">{{ preset.label }}</span>
                  <span class="h-5 w-5 rounded-full border-2 border-white shadow-sm" :style="{ backgroundColor: preset.values.table_header_background }" />
                </span>
                <span class="mt-2 block text-xs font-medium leading-5">{{ preset.description }}</span>
              </button>
            </div>
            <div class="studio-table-stage">
              <div class="grid gap-3 sm:grid-cols-3">
                <label class="studio-color-field">Cabeçalho
                  <ColorInput v-model="props.layoutSchema.table_header_background" type="color" />
                </label>
                <label class="studio-color-field">Texto
                  <ColorInput v-model="props.layoutSchema.table_header_text_color" type="color" />
                </label>
                <label class="studio-color-field">Bordas
                  <ColorInput v-model="props.layoutSchema.table_border_color" type="color" />
                </label>
                <label class="studio-color-field">Cartões
                  <ColorInput v-model="props.layoutSchema.table_summary_background" type="color" />
                </label>
                <label class="studio-color-field">Texto dos cartões
                  <ColorInput v-model="props.layoutSchema.table_summary_text_color" type="color" />
                </label>
                <label class="studio-color-field">Texto auxiliar
                  <ColorInput v-model="props.layoutSchema.table_summary_muted_color" type="color" />
                </label>
                <label class="studio-compact-field">Tamanho da fonte
                  <BaseInput v-model.number="props.layoutSchema.table_font_size" type="number" min="8" max="16" />
                </label>
                <label class="studio-compact-field sm:col-span-2">Espaçamento interno · {{ tableStyleSettings.table_cell_padding }} px
                  <RangeInput v-model.number="props.layoutSchema.table_cell_padding" type="range" min="2" max="24" />
                </label>
              </div>
              <div class="mt-5 overflow-hidden rounded-[1.6rem] border border-[var(--ds-border)] bg-[var(--ds-panel-raised)] shadow-sm dark:border-[var(--ds-border-strong)] dark:bg-[var(--ds-canvas)]">
                <div class="flex items-center justify-between border-b border-[var(--ds-border)] px-5 py-4 dark:border-[var(--ds-border-strong)]">
                  <div>
                    <div class="studio-output-eyebrow">Pré-visualização real</div>
                    <div class="mt-1 text-sm font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">Tabela analítica bilingue</div>
                  </div>
                  <span class="studio-toolbar-status text-xs font-black">{{ tableStyleSettings.table_font_size }} px</span>
                </div>
                <DataTable class="w-full border-collapse">
                  <thead>
                    <tr>
                      <th class="border text-left uppercase tracking-[0.12em]" :style="tablePreviewHeaderStyle">Parâmetro</th>
                      <th class="border text-left uppercase tracking-[0.12em]" :style="tablePreviewHeaderStyle">Resultado</th>
                      <th class="border text-left uppercase tracking-[0.12em]" :style="tablePreviewHeaderStyle">Unidade</th>
                    </tr>
                  </thead>
                  <tbody class="text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">
                    <tr>
                      <td class="border" :style="tablePreviewCellStyle">Proteína<span class="block text-[0.8em] opacity-65">Protein</span></td>
                      <td class="border font-black" :style="tablePreviewCellStyle">12,4 ± 0,3</td>
                      <td class="border" :style="tablePreviewCellStyle">g/100g</td>
                    </tr>
                    <tr>
                      <td class="border" :style="tablePreviewCellStyle">Humidade<span class="block text-[0.8em] opacity-65">Moisture</span></td>
                      <td class="border font-black" :style="tablePreviewCellStyle">8,1 ± 0,2</td>
                      <td class="border" :style="tablePreviewCellStyle">%</td>
                    </tr>
                  </tbody>
                </DataTable>
                <div class="grid gap-3 border-t border-[var(--ds-border)] p-4 dark:border-[var(--ds-border-strong)] sm:grid-cols-2">
                  <div class="rounded-2xl border p-4" :style="tablePreviewSummaryStyle">
                    <span class="block text-xs font-black uppercase tracking-[0.18em]" :style="tablePreviewSummaryMutedStyle">Amostra</span>
                    <span class="mt-1 block text-sm font-black">SE-2026-0142</span>
                    <span class="mt-2 block text-xs leading-5" :style="tablePreviewSummaryMutedStyle">Cartão de identificação persistido no PDF.</span>
                  </div>
                  <div class="rounded-2xl border p-4" :style="tablePreviewSummaryStyle">
                    <span class="block text-xs font-black uppercase tracking-[0.18em]" :style="tablePreviewSummaryMutedStyle">Validação / Validation</span>
                    <span class="mt-1 block text-sm font-black">Direcção Técnica</span>
                    <span class="mt-2 block text-xs leading-5" :style="tablePreviewSummaryMutedStyle">Mesmas cores na pré-visualização e na exportação.</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </section>

        <section v-show="pdfWorkspaceSection === 'page'" class="studio-output-panel">
          <div class="studio-output-panel__heading">
            <div>
              <div class="studio-output-eyebrow">Geometria de emissão</div>
              <h3 class="studio-output-title">Página, orientação e área útil</h3>
              <p class="studio-output-description">Escolha uma configuração segura e use medidas exactas apenas quando o documento exigir um formato especializado.</p>
            </div>
            <div class="rounded-[1.25rem] border px-4 py-3 text-sm" :class="exportSetupStatus.class">
              <div class="font-black">{{ exportSetupStatus.label }}</div>
              <div class="mt-1 text-xs">{{ printableAreaSummary }}</div>
            </div>
          </div>

          <div class="mt-6">
            <div class="studio-output-eyebrow">Formato da página</div>
            <div class="mt-3 grid gap-3 md:grid-cols-4">
              <button
                v-for="option in pageFormatOptions"
                :key="`output-page-${option.value}`"
                type="button"
                class="studio-format-card"
                :class="{ 'studio-format-card--active': props.exportSettings.paper_size === option.value }"
                @click="applyPageFormat(option)"
              >
                <span class="studio-format-card__paper" :class="{ 'studio-format-card__paper--landscape': props.exportSettings.orientation === 'L' }" />
                <span>
                  <span class="block text-sm font-black">{{ option.label }}</span>
                  <span class="mt-1 block text-xs font-medium leading-5">{{ option.description }}</span>
                </span>
              </button>
            </div>
          </div>

          <div class="mt-6 grid gap-5 xl:grid-cols-[minmax(0,1fr)_310px]">
            <div>
              <div class="flex items-center justify-between gap-3">
                <div class="studio-output-eyebrow">Perfis de margem</div>
                <span class="studio-toolbar-status text-xs font-black">{{ printableAreaSummary }}</span>
              </div>
              <div class="mt-3 grid gap-3 md:grid-cols-2">
                <button
                  v-for="profile in marginProfileOptions"
                  :key="`output-margin-${profile.key}`"
                  type="button"
                  class="studio-preset-card"
                  :class="{ 'studio-preset-card--active': activeMarginProfileKey === profile.key }"
                  @click="applyMarginProfile(profile)"
                >
                  <span class="text-sm font-black">{{ profile.label }}</span>
                  <span class="mt-2 block text-xs font-medium leading-5">{{ profile.description }}</span>
                </button>
              </div>
            </div>
            <div class="studio-page-specimen">
              <div class="studio-page-specimen__sheet" :class="{ 'studio-page-specimen__sheet--landscape': props.exportSettings.orientation === 'L' }">
                <div class="studio-page-specimen__safe" />
              </div>
              <div class="mt-4 text-center">
                <div class="text-sm font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ previewPageSummary }}</div>
                <div class="mt-1 text-xs font-medium text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">{{ previewMarginSummary }}</div>
              </div>
              <div class="mt-4 grid grid-cols-2 gap-2">
                <button
                  v-for="option in orientationOptions"
                  :key="`output-orientation-${option.value}`"
                  type="button"
                  class="studio-orientation-button"
                  :class="{ 'studio-orientation-button--active': props.exportSettings.orientation === option.value }"
                  @click="props.exportSettings.orientation = option.value"
                >
                  {{ option.label }}
                </button>
              </div>
            </div>
          </div>

          <details class="studio-advanced-panel mt-5">
            <summary>Medidas exactas da página e margens</summary>
            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
              <label v-if="props.exportSettings.paper_size === 'custom'" class="studio-compact-field">Largura (mm)
                <BaseInput v-model.number="props.exportSettings.custom_page_width" type="number" min="50" max="2000" step="1" />
              </label>
              <label v-if="props.exportSettings.paper_size === 'custom'" class="studio-compact-field">Altura (mm)
                <BaseInput v-model.number="props.exportSettings.custom_page_height" type="number" min="50" max="2000" step="1" />
              </label>
              <label class="studio-compact-field">Topo (mm)
                <BaseInput v-model.number="props.exportSettings.margin_top" type="number" min="0" max="200" step="1" />
              </label>
              <label class="studio-compact-field">Direita (mm)
                <BaseInput v-model.number="props.exportSettings.margin_right" type="number" min="0" max="200" step="1" />
              </label>
              <label class="studio-compact-field">Base (mm)
                <BaseInput v-model.number="props.exportSettings.margin_bottom" type="number" min="0" max="200" step="1" />
              </label>
              <label class="studio-compact-field">Esquerda (mm)
                <BaseInput v-model.number="props.exportSettings.margin_left" type="number" min="0" max="200" step="1" />
              </label>
              <label class="studio-compact-field">Topo inicial (mm)
                <BaseInput v-model.number="props.exportSettings.first_page_margin_top" type="number" min="0" max="250" step="1" />
              </label>
            </div>
          </details>

          <div v-if="exportSetupIssues.length" class="mt-5 grid gap-3 md:grid-cols-2">
            <div v-for="issue in exportSetupIssues" :key="`output-${issue.title}`" class="studio-output-warning">
              <div class="text-sm font-black">{{ issue.title }}</div>
              <div class="mt-1 text-xs font-medium leading-5">{{ issue.description }}</div>
            </div>
          </div>
        </section>

        <section v-show="pdfWorkspaceSection === 'output'" class="studio-output-panel">
          <div class="studio-output-panel__heading">
            <div>
              <div class="studio-output-eyebrow">Motor de emissão</div>
              <h3 class="studio-output-title">Escolha a fidelidade adequada ao documento</h3>
              <p class="studio-output-description">Chrome é recomendado para composição moderna, gráficos e posicionamento. mPDF continua disponível para documentos clássicos e ambientes conservadores.</p>
            </div>
            <span class="rounded-full border px-3 py-1 text-xs font-black uppercase tracking-[0.14em]" :class="studioQualityStatus.class">{{ studioQualityStatus.label }}</span>
          </div>

          <div class="mt-6 grid gap-4 lg:grid-cols-2">
            <button
              v-for="option in rendererOptions.filter((renderer) => renderer.value !== 'canva')"
              :key="`output-renderer-${option.value}`"
              type="button"
              class="studio-renderer-card"
              :aria-pressed="props.form.renderer === option.value"
              :class="{ 'studio-renderer-card--active': props.form.renderer === option.value }"
              :disabled="!option.available"
              @click="props.form.renderer = option.value"
            >
              <span class="flex items-start justify-between gap-4">
                <span>
                  <span class="block text-sm font-black">{{ option.label }}</span>
                  <span class="mt-2 block text-xs font-medium leading-5">{{ option.description }}</span>
                </span>
                <span class="studio-renderer-card__badge">{{ option.badge }}</span>
              </span>
            </button>
          </div>

          <div class="mt-6 grid gap-5 xl:grid-cols-[minmax(0,1fr)_360px]">
            <div>
              <div class="studio-output-eyebrow">Validação antes de emitir</div>
              <div v-if="studioQualityIssues.length" class="mt-3 grid gap-3 md:grid-cols-2">
                <button
                  v-for="issue in studioQualityIssues"
                  :key="`output-quality-${issue.key}`"
                  type="button"
                  class="studio-quality-card"
                  @click="focusQualityIssue(issue)"
                >
                  <span class="text-sm font-black">{{ issue.title }}</span>
                  <span class="mt-1 block text-xs font-medium leading-5">{{ issue.description }}</span>
                </button>
              </div>
              <div v-else class="mt-3 rounded-[1.4rem] border border-emerald-200 bg-emerald-50 px-4 py-4 text-sm font-black text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100">
                O documento passou as verificações estruturais do estúdio.
              </div>
            </div>
            <div class="studio-emission-card">
              <div class="studio-output-eyebrow">Resumo de emissão</div>
              <dl class="mt-4 space-y-3 text-sm">
                <div class="flex items-start justify-between gap-4"><dt class="text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">Página</dt><dd class="text-right font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ selectedPageFormatOption.label }}</dd></div>
                <div class="flex items-start justify-between gap-4"><dt class="text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">Área útil</dt><dd class="text-right font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ printableAreaSummary }}</dd></div>
                <div class="flex items-start justify-between gap-4"><dt class="text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">Renderizador</dt><dd class="text-right font-black text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ selectedRendererOption.label }}</dd></div>
              </dl>
              <button type="button" class="studio-output-action studio-output-action--primary mt-5 w-full justify-center" :disabled="draftPreviewBusy || props.form.processing" @click="previewDraftPdf">
                <EyeIcon class="h-4 w-4" />
                {{ draftPreviewBusy ? studioCopy('draft_preview.generating', {}, 'A gerar PDF...') : studioCopy('draft_preview.action', {}, 'Pré-visualizar PDF') }}
              </button>
              <a v-if="props.previewPdfHref" :href="props.previewPdfHref" target="_blank" class="studio-output-action mt-3 w-full justify-center">
                <EyeIcon class="h-4 w-4" />
                {{ studioCopy('draft_preview.saved_preview', {}, 'Abrir PDF guardado') }}
              </a>
              <button type="button" class="studio-output-action studio-output-action--primary mt-3 w-full justify-center" :disabled="props.form.processing" @click="submit">
                {{ props.form.processing ? 'A guardar…' : props.submitLabel }}
              </button>
              <p v-if="draftPreviewError" class="mt-3 rounded-2xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-bold leading-5 text-rose-800 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-100">
                {{ draftPreviewError }}
              </p>
            </div>
          </div>

          <details class="studio-advanced-panel mt-5">
            <summary>Notas técnicas do renderizador</summary>
            <p class="mt-3 text-xs font-medium leading-6 text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">
              O mPDF utiliza principalmente CSS 2.1. Para flex/grid, filtros, transformações, gráficos exportados como SVG ou imagem e posicionamento moderno, seleccione Chrome PDF. No Chrome, os cabeçalhos, os rodapés e a paginação utilizam modelos nativos.
            </p>
          </details>
        </section>
      </aside>
    </div>

    <div v-show="activeStudioPane === 'preview'" class="studio-preview-workspace">
      <div class="studio-preview-header">
        <div class="min-w-0">
          <div class="studio-output-eyebrow">Prova editorial</div>
          <div class="mt-2 flex flex-wrap items-center gap-2">
            <h2 class="text-xl font-black tracking-tight text-[var(--ds-text)] dark:text-[var(--ds-text)]">{{ previewMeta.title }}</h2>
            <span class="studio-toolbar-status text-xs font-black uppercase tracking-[0.12em]">{{ previewPageFormatLabel }}</span>
            <span class="studio-toolbar-status text-xs font-black uppercase tracking-[0.12em]">{{ printableAreaSummary }}</span>
          </div>
          <p class="mt-2 max-w-3xl text-xs font-medium leading-5 text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">{{ previewMeta.subtitle }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div class="studio-preview-toggle">
            <button type="button" :class="{ 'studio-preview-toggle__item--active': previewPageKind === 'first-page' }" :aria-pressed="previewPageKind === 'first-page'" class="studio-preview-toggle__item" @click="showPreviewScope('first-page')">Primeira</button>
            <button type="button" :class="{ 'studio-preview-toggle__item--active': previewPageKind === 'following-page' }" :aria-pressed="previewPageKind === 'following-page'" class="studio-preview-toggle__item" @click="showPreviewScope('following-page')">Seguintes</button>
          </div>
          <div class="studio-preview-toggle">
            <button type="button" :class="{ 'studio-preview-toggle__item--active': previewDisplayMode === 'paged' }" :aria-pressed="previewDisplayMode === 'paged'" class="studio-preview-toggle__item" @click="previewDisplayMode = 'paged'">Uma página</button>
            <button type="button" :class="{ 'studio-preview-toggle__item--active': previewDisplayMode === 'all' }" :aria-pressed="previewDisplayMode === 'all'" class="studio-preview-toggle__item" @click="previewDisplayMode = 'all'">Documento</button>
          </div>
          <StudioToolbox label="Vista" :view="view" />
        </div>
      </div>

      <div v-if="previewPages.length > 1" class="studio-preview-pagebar">
        <div class="studio-toolbar-group">
          <button type="button" class="studio-toolbar-icon-button" :disabled="currentPreviewPage <= 1 || previewDisplayMode === 'all'" aria-label="Página anterior" @click="stepPreviewPage(-1)">‹</button>
          <span class="min-w-16 px-2 text-center text-xs font-black tracking-[0.08em] text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">{{ currentPreviewPage }}/{{ previewPages.length }}</span>
          <button type="button" class="studio-toolbar-icon-button" :disabled="currentPreviewPage >= previewPages.length || previewDisplayMode === 'all'" aria-label="Página seguinte" @click="stepPreviewPage(1)">›</button>
        </div>
        <div class="flex min-w-0 flex-1 gap-2 overflow-x-auto py-1">
          <button
            v-for="pageNumber in previewPages.length"
            :key="`preview-nav-${pageNumber}`"
            type="button"
            class="studio-preview-page-chip"
            :class="{ 'studio-preview-page-chip--active': currentPreviewPage === pageNumber && previewDisplayMode !== 'all' }"
            @click="setPreviewPage(pageNumber)"
          >
            <span class="studio-preview-page-chip__paper" />
            Página {{ pageNumber }}
          </button>
        </div>
      </div>

      <div class="studio-preview-stage">
        <StudioPaper v-for="(page, index) in visiblePreviewPages" :key="page.pageNumber" :page="page"
          v-bind="paperOptions" :segments="index === 0 ? previewSegments : undefined" :rulers="view.show_canvas_rulers"
          @measured="recordFlowBreaks('preview', $event)" />
      </div>

      <p class="mt-4 text-center text-xs font-medium text-[var(--ds-text-muted)] dark:text-[var(--ds-text-muted)]">
        Esta pré-visualização serve para a composição editorial. No PDF final, cabeçalhos, rodapés, margens, orientação, fundo, paginação e o âmbito por página dos blocos do corpo são respeitados.
      </p>
    </div>

    <StudioMediaPicker v-if="media.target" :media="media" :label="mediaPickerTargetLabel" />
    <div v-else-if="media.error || media.busy" class="fixed inset-x-4 bottom-4 z-50 mx-auto flex max-w-xl items-center justify-between gap-3 border border-[var(--pl-line)] bg-[var(--pl-bg)] p-4 text-sm">
      <p v-if="media.error" role="alert" class="text-[var(--pl-bad)]">{{ media.error }}</p>
      <p v-else role="status">{{ media.progress == null ? 'A preparar a imagem…' : 'A carregar ' + media.progress + '%' }}</p>
      <button v-if="media.error" type="button" class="ds-button ds-button-secondary" @click="media.close">Fechar</button>
    </div>
  </div>
</template>

<style>
.report-studio-shell {
  --studio-border: var(--ds-border);
  --studio-surface: var(--ds-panel-raised);
  --studio-tint: color-mix(in srgb, var(--pl-accent) 8%, var(--pl-bg));
  color: var(--pl-fg);

  .composition { min-width: 0; }
  .composition-heading, .stage-info, .stage-controls, .studio-context-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
  }
  .composition-heading { margin-bottom: 16px; }
  .composition-heading label {
    display: flex;
    align-items: center;
    gap: 12px;
    font-size: var(--type-body);
    font-weight: 600;
    max-width: 100%;
  }
  .composition-heading select { margin: 0; min-width: 0; }
  .workspace { container: composition / inline-size; }
  .editor-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    border: 1px solid var(--studio-border);
    background: var(--pl-layer);
    gap: 1px;
  }
  .editor-library, .editor-inspector, .editor-stage { min-width: 0; padding: 12px; }
  .editor-library, .editor-inspector { background: var(--pl-bg); }
  .editor-library { max-height: min(44dvh, 320px); overflow-y: auto; }
  .editor-stage { container: stage / inline-size; }
  .editor-tabs { display: flex; border-bottom: 1px solid var(--pl-line); }
  .editor-tabs button {
    flex: 1;
    padding: 8px 4px;
    border-bottom: 2px solid transparent;
    color: var(--pl-muted);
    font-size: var(--type-body);
    font-weight: 600;
    min-height: 44px;
  }
  .editor-tabs button[aria-pressed=true] { color: var(--pl-accent-text); border-color: currentColor; }
  .editor-library .editor-tabs { position: sticky; top: -12px; z-index: 1; background: var(--pl-bg); }
  .editor-tabs button:hover { background: var(--pl-layer); }
  .editor-grid .editor-inspector > div { padding: 0 !important; border: 0; }
  .editor-inspector .editor-tabs { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .editor-inspector button { min-height: 44px; }
  .editor-inspector .editor-tabs button { overflow-wrap: normal; }
  .editor-inspector .editor-tabs button[aria-pressed=true] { background: var(--studio-tint); }
  .editor-inspector :where(button, label, span) { overflow-wrap: anywhere; }
  .editor-grid [class*="uppercase"] { text-transform: none; letter-spacing: normal; }
  .studio-canvas-toolbar, .studio-context-bar { font-size: var(--type-body); }
  .stage-info { gap: 4px 12px; overflow-wrap: anywhere; }
  .stage-info span { font-size: var(--type-caption); color: var(--pl-muted); font-variant-numeric: tabular-nums; }
  .stage-controls { margin-top: 8px; justify-content: flex-start; }
  .studio-toolbar-select { margin: 0; min-width: 0; padding-inline: 12px 32px; min-height: 44px; }
  .studio-context-bar { background: var(--pl-bg); padding: 8px; border-left: 2px solid var(--pl-accent); }
  .stage-actions { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); }
  .stage-actions svg, .studio-toolbar-icon-button svg { width: 16px; height: 16px; }
  @container composition (min-width: 760px) {
    .editor-grid { grid-template-columns: 232px minmax(0, 1fr); }
    .editor-library { border-right: 1px solid var(--pl-line); max-height: min(960px, 88dvh); }
    .editor-inspector { grid-column: 1 / -1; }
  }
  @container composition (min-width: 1000px) {
    .editor-grid { grid-template-columns: 232px minmax(0, 1fr) 312px; }
    .editor-inspector { grid-column: auto; border-left: 1px solid var(--pl-line); max-height: min(960px, 88dvh); overflow-y: auto; }
    .editor-stage { padding: 16px; }
  }
  @container stage (max-width: 512px) {
    .stage-controls { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .stage-controls :is(.ds-button, select) { width: 100%; padding-inline: 8px; }
    .stage-controls select { padding-right: 32px; }
    .stage-actions { width: 100%; }
    .stage-actions button { min-width: 0; }
    .studio-context-bar .stage-info { width: 100%; }
  }
}

.studio-toolbar-group, .studio-context-action, .studio-toolbar-icon-button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 44px;
  min-width: 44px;
  color: var(--pl-fg);
}
.studio-toolbar-group {
  background: var(--pl-bg);
  border: 1px solid var(--pl-line);
  min-width: 0;
  font-size: var(--type-body);
  font-variant-numeric: tabular-nums;
  justify-content: space-between;
}
.studio-toolbar-icon-button { min-height: 40px; font-size: var(--type-lead); }
.studio-toolbar-icon-button:disabled { opacity: .5; cursor: not-allowed; }
.studio-context-action:hover, .studio-toolbar-icon-button:enabled:hover { background: var(--pl-raised); }
.studio-context-action--danger { color: var(--pl-bad); }

.studio-advanced-panel, .studio-composition-drawer, .studio-lifecycle-card, .studio-output-panel,
.studio-surface-card, .studio-preview-workspace {
  min-width: 0;
  border: 1px solid var(--studio-border);
  background: var(--studio-surface);
}
.studio-output-panel, .studio-lifecycle-card, .studio-advanced-panel[open], .studio-composition-drawer__content { padding: 20px; }
.studio-composition-drawer__content { border-top: 1px solid var(--studio-border); }
.studio-composition-drawer > summary, .studio-output-panel__heading, .studio-preview-header, .studio-preview-pagebar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}
.studio-composition-drawer > summary, .studio-advanced-panel > summary {
  cursor: pointer;
  list-style: none;
  padding: 16px;
  font-size: var(--type-body);
  font-weight: 600;
}
.studio-advanced-panel > summary::-webkit-details-marker, .studio-composition-drawer > summary::-webkit-details-marker { display: none; }
.studio-advanced-panel[open] > summary { margin: -16px -16px 0; }
.studio-advanced-panel > summary::after { content: '+'; float: right; font-size: var(--type-section); line-height: 1; }
.studio-advanced-panel[open] > summary::after { content: '−'; }
.studio-composition-drawer__action { color: var(--pl-accent-text); }

.studio-composition-drawer__eyebrow, .studio-output-eyebrow {
  color: var(--pl-accent-text);
  display: block;
  font-size: var(--type-caption);
  font-weight: 700;
}
.studio-composition-drawer__title, .studio-output-title {
  display: block;
  font-size: var(--type-section);
  font-weight: 700;
  line-height: 1.3;
  margin-top: 4px;
}
.studio-composition-drawer__description, .studio-output-description {
  display: block;
  color: var(--pl-muted);
  font-size: var(--type-body);
  line-height: 1.5;
  font-weight: 400;
  max-width: 72ch;
  margin-top: 8px;
}
.studio-output-command { padding: 16px 0; }
.studio-output-metric { min-width: 0; padding: 8px; border-left: 1px solid var(--studio-border); }
.studio-output-metric__value { font-weight: 700; font-size: var(--type-section); }
.studio-output-metric__label, .studio-pdf-navigation__description {
  color: var(--pl-muted);
  display: block;
  margin-top: 4px;
  font-size: var(--type-caption);
  overflow-wrap: anywhere;
}
.studio-pdf-navigation { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); border-bottom: 1px solid var(--studio-border); }
.studio-pdf-navigation__item {
  padding: 12px;
  text-align: left;
  min-height: 48px;
  font-size: var(--type-body);
  border-bottom: 2px solid transparent;
}
.studio-pdf-navigation__item:hover { background: var(--pl-layer); }
.studio-pdf-navigation__item--active { color: var(--pl-accent-text); border-color: currentColor; background: var(--studio-tint); }
.studio-pdf-navigation__label { font-weight: 700; }

.studio-output-action, .studio-surface-edit, .studio-media-picker-button, .studio-danger-action,
.studio-orientation-button, .studio-preview-page-chip, .studio-preview-toggle__item {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 8px 12px;
  min-height: 44px;
  font-size: var(--type-body);
  font-weight: 600;
  background: var(--pl-bg);
  color: var(--pl-fg);
  border: 1px solid var(--pl-line-strong);
}
.studio-output-action:hover, .studio-surface-edit:hover, .studio-orientation-button:hover, .studio-preview-page-chip:hover,
.studio-preview-toggle__item:hover, .studio-media-picker-button--secondary:hover { background: var(--pl-raised); }
.studio-output-action--primary, .studio-media-picker-button:not(.studio-media-picker-button--secondary) {
  background: var(--pl-accent);
  border-color: var(--pl-accent);
  color: var(--pl-accent-ink);
}
.studio-output-action--primary:hover, .studio-media-picker-button:not(.studio-media-picker-button--secondary):hover {
  background: var(--pl-accent-hover);
  border-color: var(--pl-accent-hover);
  color: var(--pl-accent-hover-ink);
}
.studio-media-picker-button { margin-top: 8px; }
.studio-media-picker-button--wide { width: 100%; }
.studio-danger-action { color: var(--pl-bad); border-color: currentColor; }
.studio-danger-action:hover { background: color-mix(in srgb, var(--pl-bad) 8%, var(--pl-bg)); }
.studio-surface-edit { padding-inline: 0; border: 0; color: var(--pl-accent-text); }
.studio-surface-edit:hover { text-decoration: underline; }
.studio-surface-card__preview { background: var(--pl-layer); padding: 16px; }
.studio-surface-card__paper {
  position: relative;
  aspect-ratio: 1.65;
  padding: 16px;
  background: var(--paper);
  color: var(--ink);
  border: 1px solid var(--pl-line);
  overflow: hidden;
}
.studio-surface-card__content { max-height: 100%; overflow: hidden; font-size: var(--type-caption); line-height: 1.4; }
.studio-surface-card__content--footer { position: absolute; inset: auto 16px 16px; }
.studio-surface-status, .studio-theme-badge, .studio-toolbar-status {
  background: var(--pl-layer);
  color: var(--pl-muted);
  padding: 4px 8px;
  font-size: var(--type-caption);
  font-weight: 600;
  text-transform: none;
  letter-spacing: normal;
}
.studio-surface-status--ready {
  background: color-mix(in srgb, var(--pl-ok) 8%, var(--pl-bg));
  color: var(--pl-ok);
}
.studio-background-card, .studio-table-stage, .studio-page-specimen, .studio-emission-card, .studio-output-warning {
  padding: 16px;
  min-width: 0;
  border: 1px solid var(--studio-border);
  background: var(--pl-layer);
}
.studio-background-card__preview { aspect-ratio: 1.25; background: var(--pl-bg) var(--studio-checker); overflow: hidden; }
.studio-output-warning { font-size: var(--type-body); color: var(--pl-muted); line-height: 1.5; }
.studio-output-warning { border-left: 2px solid var(--pl-bad); }

.studio-setup-field, .studio-code-field, .studio-compact-field, .studio-color-field {
  display: block;
  font-size: var(--type-body);
  color: var(--pl-fg);
  font-weight: 600;
}
.studio-inspector-select, :is(.studio-setup-field, .studio-compact-field, .studio-code-field, .studio-color-field) :is(input, select, textarea) {
  display: block;
  width: 100%;
  min-height: 44px;
  padding: 8px 12px;
  margin-top: 8px;
  border: 1px solid var(--pl-line-strong);
  font-size: var(--type-body);
  font-weight: 400;
  background-color: var(--pl-bg);
  color: var(--pl-fg);
}
.studio-inspector-select, :is(.studio-setup-field, .studio-compact-field) select { padding-right: 40px; }
.studio-inspector-select--compact { margin-top: 0; }
.studio-setup-field__error { display: block; color: var(--pl-bad); margin-top: 4px; }
.studio-compact-field input[type="range"] { padding: 0; border: 0; }
.studio-color-field input[type="color"] { padding: 4px; }
.studio-code-field textarea { font-family: var(--pl-mono); font-size: var(--type-caption); line-height: 1.5; }
.report-studio-shell textarea { resize: vertical; }

.studio-preset-card,
.studio-renderer-card,
.studio-quality-card {
  background: var(--pl-bg);
  border: 1px solid var(--pl-line);
  color: var(--pl-fg);
  padding: 16px;
  text-align: left;
  transition: border-color 120ms var(--pl-ease);
  width: 100%;
}

.studio-preset-card:hover,
.studio-renderer-card:hover:not(:disabled),
.studio-quality-card:hover {
  border-color: var(--pl-accent-text);
}

.studio-preset-card--active,
.studio-renderer-card--active {
  background: var(--pl-accent);
  border-color: var(--pl-accent);
  color: var(--pl-accent-ink);
}

.studio-renderer-card:disabled {
  cursor: not-allowed;
  color: var(--pl-muted);
  background: var(--pl-layer);
}

.studio-renderer-card__badge {
  background: var(--pl-raised);
  color: inherit;
  flex-shrink: 0;
  font: 500 var(--type-caption)/1.5 var(--pl-mono);
  padding: 4px 8px;
}

.studio-renderer-card--active .studio-renderer-card__badge {
  background: color-mix(in srgb, var(--pl-accent-ink) 8%, transparent);
}

.studio-format-card, .studio-lifecycle-option, .studio-default-toggle, .studio-theme-card {
  border: 1px solid var(--pl-line);
  padding: 12px;
  text-align: left;
  width: 100%;
  min-width: 0;
}
.studio-format-card, .studio-lifecycle-option, .studio-default-toggle { display: flex; gap: 12px; align-items: flex-start; }
.studio-default-toggle { cursor: pointer; }
.studio-default-toggle input { flex-shrink: 0; margin-top: 4px; }
.studio-format-card { align-items: center; }
.studio-format-card:hover, .studio-theme-card:hover, .studio-lifecycle-option:hover, .studio-default-toggle:hover {
  border-color: var(--pl-accent);
}
.studio-lifecycle-option--active, .studio-format-card--active, .studio-theme-card--active,
.studio-orientation-button--active, .studio-preview-page-chip--active, .studio-preview-toggle__item--active {
  background: var(--studio-tint);
  color: var(--pl-accent-text);
  border-color: var(--pl-accent);
}
.studio-lifecycle-option__mark {
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  margin-top: 4px;
  border: 1px solid var(--pl-line-strong);
  background: var(--pl-bg);
}
.studio-lifecycle-option--active .studio-lifecycle-option__mark {
  background: var(--pl-accent);
  border-color: var(--pl-accent);
  box-shadow: inset 0 0 0 3px var(--pl-bg);
}
.studio-format-card__paper, .studio-theme-card__specimen, .studio-page-specimen__sheet, .studio-preview-page-chip__paper {
  background: var(--paper);
  border: 1px solid var(--pl-line-strong);
  display: block;
}
.studio-format-card__paper { height: 48px; width: 32px; flex-shrink: 0; }
.studio-format-card__paper--landscape { height: 32px; width: 48px; }
.studio-page-specimen__sheet { aspect-ratio: 210 / 297; margin-inline: auto; max-height: 240px; position: relative; }
.studio-page-specimen__sheet--landscape { aspect-ratio: 297 / 210; }
.studio-page-specimen__safe { border: 1px dashed var(--action); inset: 12%; position: absolute; }
.studio-theme-card__specimen { min-height: 120px; padding: 12px; }
.studio-theme-card__accent { display: block; height: 8px; width: 58%; }
.studio-theme-card__line { background: var(--pl-line); height: 4px; display: block; width: 74%; margin-top: 8px; }
.studio-theme-card__line--strong { background: var(--ink); height: 8px; width: 48%; margin-top: 12px; }
.studio-theme-card__table { border: 1px solid var(--pl-line); display: grid; grid-template-columns: repeat(3, 1fr); margin-top: 12px; }
.studio-theme-card__table span { display: block; height: 24px; }
.studio-theme-card__table span + span { border-left: 1px solid var(--pl-line); }
.studio-preview-header, .studio-preview-pagebar { border-bottom: 1px solid var(--studio-border); padding: 16px; }
.studio-preview-header > div { max-width: 100%; }
.studio-preview-toggle { display: flex; }
.studio-preview-toggle__item + .studio-preview-toggle__item { margin-left: -1px; }
.studio-preview-toggle__item--active { position: relative; z-index: 1; }
.studio-preview-page-chip { flex-shrink: 0; }
.studio-preview-page-chip__paper { width: 16px; height: 20px; }
.studio-preview-stage { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; background: var(--pl-layer); padding: 16px; }
.report-studio-shell .paper-size { outline: 1px solid var(--pl-line); }

@media (max-width: 767px) {
  .studio-pdf-navigation { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .studio-pdf-navigation__description { display: none; }
  .studio-setup-field :is(input, select, textarea), .studio-compact-field :is(input, select) { font-size: var(--type-lead); }
  .studio-output-panel, .studio-lifecycle-card, .studio-composition-drawer__content { padding: 12px; }
  .studio-preview-pagebar { flex-direction: column; align-items: stretch; gap: 4px; }
  .studio-preview-pagebar .studio-toolbar-group { align-self: center; }
  .studio-preview-header, .studio-preview-pagebar, .studio-preview-stage { padding: 8px; }
  .studio-output-action { width: 100%; }
}
</style>
