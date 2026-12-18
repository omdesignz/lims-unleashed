import { computed, reactive, ref, watch } from 'vue'
import { flowPages } from '../Support/report-studio-pagination.mjs'
import { mediaAssetDocumentUrl } from '../Support/report-studio-media-assets.mjs'

import { defaultStudioChartPalette } from '../Support/report-studio-chart-palette.mjs'

const placements = {
  top: { y: 0 }, middle: { y: 35 }, bottom: { y: 72 },
  full: { width: 100, x: 0 }, wide: { width: 84, x: 8 }, half: { width: 48, x: 0 }, third: { width: 31, x: 0 },
}

function blockId() {
  return 'block-' + crypto.getRandomValues(new Uint32Array(4)).join('-')
}

export function useStudioBlocks({ schema, target, page, surfaces, report = false, proposal }) {
  const view = report ? computed(schema) : ref({
    show_canvas_grid: true, page_safe_area: true, snap_to_grid: true, snap_grid_size: 4,
  })
  if (report) {
    watch(view, layout => {
      for (const key of ['show_canvas_grid', 'page_safe_area', 'show_canvas_rulers', 'snap_to_grid']) {
        if (typeof layout[key] !== 'boolean') layout[key] = true
      }
      layout.snap_grid_size = Math.max(1, Math.min(24, Math.round(Number(layout.snap_grid_size) || 4)))
    }, { immediate: true, flush: 'sync' })
  }

  const canvasBlocks = computed(() => schema().canvas_blocks)
  const visibleCanvasBlocks = computed(() => report ? canvasBlocks.value.filter(block => !block.is_hidden) : canvasBlocks.value)
  const groups = computed(() => surfaces.map(surface => ({
    ...surface,
    blocks: canvasBlocks.value.filter(block => block.surface === surface.value)
      .sort((a, b) => Number(b.z_index ?? 10) - Number(a.z_index ?? 10)),
  })).filter(group => group.blocks.length))
  const previewContentBlocks = computed(() => visibleCanvasBlocks.value.filter(block => block.surface === 'content'))
  const previewFooterBlocks = computed(() => visibleCanvasBlocks.value.filter(block => block.surface === 'footer_html'))

  function previewHeaderBlocksForPage(number) {
    const surface = number === 1 ? 'first_page_header_html' : 'default_header_html'
    return visibleCanvasBlocks.value.filter(block => block.surface === surface)
  }

  function inFlow(block) {
    return block?.surface === 'content' && block.block_kind === 'chart_snapshot' && [true, 1, '1'].includes(block.flow_with_text)
  }

  function previewContentBlocksForPage(number, inline = false) {
    return previewContentBlocks.value.filter(block => {
      if (inFlow(block) !== inline) return false
      switch (block.page_scope) {
        case 'all': return true
        case 'following': return number > 1
        case 'specific': return Number(block.page_number) === number
        default: return number === 1
      }
    })
  }

  function pages(body, render) {
    return body.split(/<pagebreak\b[^>]*\/?>/i).map((segment, index) => {
      const charts = previewContentBlocksForPage(index + 1, true)
        .sort((a, b) => Number(a.z_index ?? 10) - Number(b.z_index ?? 10))
      return charts.map(render).join('') + segment.trim()
    })
  }

  const selectedCanvasBlockId = ref(null)
  const selectedCanvasBlock = computed(() => canvasBlocks.value.find(block => block.id === selectedCanvasBlockId.value) ?? null)

  watch(canvasBlocks, blocks => {
    if (!Array.isArray(blocks)) {
      schema().canvas_blocks = []
      return
    }

    // Older copies could share their original's ID. Keep the first ID stable.
    const ids = new Set()
    for (const block of blocks) {
      if (!block.id || ids.has(block.id)) block.id = blockId()
      ids.add(block.id)
    }
    if (!ids.has(selectedCanvasBlockId.value)) selectedCanvasBlockId.value = null
  }, { immediate: true, flush: 'sync' })

  function normalizePlacement(block) {
    if (!surfaces.some(option => option.value === block.surface)) block.surface = 'content'
    if (block.surface !== 'content') block.page_scope = 'all'
    else block.page_scope ||= 'first'
    const number = Number(block.page_number)
    block.page_number = block.page_scope !== 'specific' ? null
      : Number.isInteger(number) && number >= 1 ? number : page() || 1
  }

  watch(() => {
    const block = selectedCanvasBlock.value
    return block && [block.id, block.surface, block.page_scope, block.page_number, page()]
  }, () => {
    if (selectedCanvasBlock.value) normalizePlacement(selectedCanvasBlock.value)
  })

  function create(overrides = {}) {
    const surface = overrides.surface || (target.value === 'styles_css' ? 'content' : target.value)
    return {
      title: 'Novo bloco', block_kind: 'rich_text', surface, content_html: '<p>Novo conteúdo editorial</p>',
      image_url: '', image_alt: '', image_fit: 'contain', image_position: 'center center',
      qr_content: report ? '{{document_code}}' : '{proposal_number}', qr_label: '', qr_foreground_color: '#0f172a',
      qr_background_color: '#ffffff', qr_error_correction: 'low', qr_margin: 8,
      chart_title: '', chart_caption: '', chart_svg: '', chart_image_url: '', chart_type: 'bar',
      chart_labels: '', chart_values: '', chart_colors: defaultStudioChartPalette.join(', '),
      chart_primary_color: '#143d37', chart_background_color: '#f8f4ea', chart_show_values: true,
      x: 0, y: 0, width: 100, min_height: 0, z_index: 10, padding: 12,
      background_color: '', background_image: '', background_image_fit: 'cover', background_image_position: 'center center',
      overlay_color: '', overlay_opacity: 0.35, text_color: '', border_width: 0, border_color: '', border_radius: 16,
      opacity: 1, text_align: 'left', font_size: null, line_height: null,
      signature_label: '', signature_name: '', signature_title: '', signature_image: '',
      signature_image_fit: 'contain', signature_image_position: 'center center', signature_image_width: 180,
      signature_image_height: 72, signature_line_style: 'solid', signature_align: 'left', signature_show_date: false,
      signature_date_label: '', page_scope: surface === 'content' ? 'first' : 'all', page_number: null, is_locked: false,
      ...(report && {
        asset_id: '', asset_label: '', asset_source: '', asset_mime_type: '', asset_size: null,
        rotation_deg: 0, shadow_preset: 'soft', is_hidden: false,
      }),
      ...overrides,
      id: overrides.id || blockId(),
    }
  }

  function add(values) {
    const block = create(values)
    canvasBlocks.value.push(block)
    selectedCanvasBlockId.value = block.id
    return selectedCanvasBlock.value
  }

  function insert(kind, source = '') {
    const framed = { content_html: '', background_color: 'rgba(255,255,255,0.92)', border_width: 1, border_color: 'rgba(148,163,184,0.28)' }
    switch (kind) {
      case 'image':
      case 'cover':
        return add({
          block_kind: 'image', content_html: '', image_url: source, padding: 0, background_color: 'transparent',
          ...(kind === 'image'
            ? { title: 'Imagem livre', width: 36, min_height: 160, border_radius: 18, ...(report && { shadow_preset: 'none' }) }
            : { title: 'Imagem posicionável', image_alt: report ? 'Imagem do documento' : 'Imagem da proposta',
                image_fit: 'cover', width: 44, min_height: 180, border_radius: 22 }),
        })
      case 'stamp':
        return add({
          title: 'Carimbo sobreposto', block_kind: 'stamp', content_html: '', width: 24, min_height: 120, padding: 0,
          z_index: 40, background_color: 'transparent', border_radius: 999, opacity: 0.86,
          ...(report && { rotation_deg: -8, shadow_preset: 'stamp' }),
        })
      case 'qr_code':
        return add({
          ...framed, title: 'QR de validação', block_kind: 'qr_code', width: 18, min_height: 130, padding: 10,
          z_index: 35, border_radius: 20, qr_label: 'Verificar autenticidade',
          qr_content: report ? '{{document_code}} · {{customer_name}} · {{issue_date}}' : '{proposal_number} · {customer_name} · {issue_date}',
        })
      case 'chart_snapshot': {
        const title = report ? 'Gráfico do relatório' : 'Resumo visual da proposta'
        return add({
          title, block_kind: kind, chart_title: title, chart_colors: [...defaultStudioChartPalette],
          content_html: '', flow_with_text: true, width: 64, x: 18, padding: 0, border_radius: 0, background_color: 'transparent',
          ...(report ? {
            chart_image_url: source, chart_labels: ['Recepção', 'Validação', 'Emissão'], chart_values: [18, 12, 9],
            shadow_preset: 'none',
          } : {
            chart_labels: ['Âmbito', 'Amostras', 'Serviços'], chart_values: [3, 5, 8],
          }),
        })
      }
      case 'lab':
      case 'client':
      case 'approval':
      case 'saved': {
        const [title, signature_title] = {
          lab: ['Assinatura do laboratório', 'Direcção técnica'],
          client: ['Aceitação do cliente', 'Cliente / representante'],
          approval: ['Validação formal', 'Aprovação e compromisso'],
          saved: ['Assinatura autorizada', 'Aprovação e compromisso'],
        }[kind]
        return add({
          ...framed, title, block_kind: 'signature', width: 42, min_height: 120, padding: 18, border_radius: 24,
          signature_title, signature_label: title, signature_name: kind === 'client' ? '{{customer_name}}' : '{{lab_name}}',
          signature_align: kind === 'client' ? 'right' : 'left',
          ...(kind === 'saved' && {
            title: `Assinatura guardada · ${source.label}`.slice(0, 255),
            signature_name: source.label || '{{lab_name}}', signature_image: mediaAssetDocumentUrl(source),
          }),
        })
      }
    }
  }

  function duplicate(block) {
    const copy = JSON.parse(JSON.stringify(block))
    delete copy.id
    copy.title = Array.from(block.title || 'Bloco').slice(0, 247).join('') + ' (cópia)'
    copy.x = Math.max(0, Math.min(100 - Number(block.width || 100), Number(block.x || 0) + 2))
    copy.y = Math.min(98, Number(block.y || 0) + 2)
    copy.is_locked = false
    if (report) copy.is_hidden = false
    return add(copy)
  }

  function remove(id) {
    const index = canvasBlocks.value.findIndex(block => block.id === id)
    if (index === -1) return
    const [removed] = canvasBlocks.value.splice(index, 1)
    if (selectedCanvasBlockId.value !== id) return
    const nearby = [...canvasBlocks.value.slice(0, index).reverse(), ...canvasBlocks.value.slice(index)]
    const next = nearby.find(block => block.surface === removed.surface && !block.is_hidden)
      ?? nearby.find(block => !block.is_hidden)
    selectedCanvasBlockId.value = next?.id ?? null
  }

  function arrange(position) {
    const block = selectedCanvasBlock.value
    if (!block) return
    const remaining = Math.max(0, 100 - Number(block.width || 100))
    if (typeof position === 'object') Object.assign(block, position)
    else if (position in placements) Object.assign(block, placements[position])
    else block.x = { left: 0, center: remaining / 2, right: remaining }[position]
  }

  function layer(direction) {
    const block = selectedCanvasBlock.value
    if (!block) return
    if (typeof direction === 'number') {
      block.z_index = Math.min(999, Math.max(0, Number(block.z_index ?? 10) + direction))
      return
    }
    const layers = canvasBlocks.value.filter(other => other.id !== block.id && other.surface === block.surface && !other.is_hidden)
      .map(other => Number(other.z_index ?? 10))
    block.z_index = !layers.length ? 10 : direction === 'front'
      ? Math.min(999, Math.max(...layers) + 1) : Math.max(0, Math.min(...layers) - 1)
  }

  function lockSurface(surface, locked) {
    for (const block of canvasBlocks.value) {
      if (block.surface === surface) block.is_locked = locked
    }
  }

  function normalizeCanvasBlockPlacements() {
    canvasBlocks.value.forEach(normalizePlacement)
  }

  function append(html) {
    const surface = target.value
    if (surface !== 'styles_css' && !surfaces.some(option => option.value === surface)) return
    const body = surface === 'content'
    const key = body && report ? 'body_html' : surface
    const document = body && !report ? proposal : schema()
    document[key] = ((document[key] || '') + '\n\n' + html).trim()
  }

  return {
    view, canvasBlocks, selectedCanvasBlockId, selectedCanvasBlock, normalizeCanvasBlockPlacements,
    visibleCanvasBlocks, previewContentBlocks, previewFooterBlocks, previewHeaderBlocksForPage, previewContentBlocksForPage,
    canvas: reactive({
      pages, inFlow, previewHeaderBlocksForPage, previewContentBlocksForPage, previewFooterBlocks,
      inline: computed(() => inFlow(selectedCanvasBlock.value)),
      report, surfaces, groups, blocks: canvasBlocks, selected: selectedCanvasBlock, id: selectedCanvasBlockId,
      create, add, append, insert, duplicate, remove, arrange, layer, lockSurface,
    }),
  }
}

export function useStudioPages(segments, active, mode) {
  const breaks = ref({ editor: null, preview: null })
  const previewPages = computed(() => flowPages(segments.value, breaks.value.preview ?? breaks.value.editor ?? []))
  const currentPreviewPage = computed(() => Math.max(1, Math.min(active.value, previewPages.value.length)))
  const editorCanvasPage = computed(() => ({
    content: '', segmentNumber: 1, flowIndex: 0, offset: 0, limit: null,
    ...previewPages.value[currentPreviewPage.value - 1], pageNumber: currentPreviewPage.value,
  }))
  const visiblePreviewPages = computed(() => mode.value === 'all'
    ? previewPages.value.map((page, index) => ({ ...page, pageNumber: index + 1 }))
    : [editorCanvasPage.value])

  function recordFlowBreaks(source, offsets) {
    if (JSON.stringify(breaks.value[source]) !== JSON.stringify(offsets)) breaks.value[source] = offsets
  }

  return {
    previewPages, currentPreviewPage, visiblePreviewPages, editorCanvasPage, recordFlowBreaks,
    currentPreviewSegment: computed(() => editorCanvasPage.value.segmentNumber),
  }
}

// Build alignment targets once per gesture. Horizontal units are percentages,
// while a block's height is measured in unscaled document pixels.
export function studioBlockDrag({ origin, peers, width, height, scale, resize, grid }) {
  const pixelsPerPercent = height / scale / 100
  const horizontal = []
  const vertical = []
  for (const peer of peers) {
    const left = Number(peer.x || 0)
    const top = Number(peer.y || 0)
    const peerWidth = Number(peer.width || 100)
    const peerHeight = Number(peer.min_height || 0)
    if (resize) {
      for (const edge of [left, left + peerWidth]) horizontal.push([edge - origin.x, edge])
      for (const edge of [top, top + peerHeight / pixelsPerPercent]) vertical.push([(edge - origin.y) * pixelsPerPercent, edge])
    } else {
      for (const fraction of [0, 1, 0.5]) {
        horizontal.push([left + (peerWidth - origin.width) * fraction, left + peerWidth * fraction])
        vertical.push([top + (peerHeight - origin.min_height) * fraction / pixelsPerPercent, top + peerHeight * fraction / pixelsPerPercent])
      }
    }
  }

  const threshold = Math.max(1.5, (grid || 4) / 2)
  return (dx, dy, free = false) => {
    const guides = {}
    function align(axis, value, min, max, step, tolerance, targets) {
      const placed = Math.max(min, Math.min(max, !free && step ? Math.round(value / step) * step : value))
      if (free) return placed
      let nearest = Infinity
      let result = placed
      for (const [candidate, guide] of targets) {
        const distance = Math.abs(placed - candidate)
        if (candidate < min || candidate > max || distance > tolerance || distance >= nearest) continue
        nearest = distance
        guides[axis] = guide
        result = candidate
      }
      return result
    }

    const x = (resize ? origin.width : origin.x) + dx * 100 / width
    const y = resize ? origin.min_height + dy / scale : origin.y + dy * 100 / height
    const values = resize ? {
      width: align('x', x, 5, Math.max(5, 100 - origin.x), grid, threshold, horizontal),
      min_height: align('y', y, 0, 4000, grid * 4, Math.max(8, (grid || 4) * 4), vertical),
    } : {
      x: align('x', x, 0, Math.max(0, 100 - origin.width), grid, threshold, horizontal),
      y: align('y', y, 0, Math.max(0, 100 - origin.min_height / pixelsPerPercent), grid, threshold, vertical),
    }
    return { values, guides }
  }
}

export function studioBlockOptions(studioCopy = (key, replacements, fallback) => fallback) {
  const backgroundFitOptions = [
    { value: 'cover', label: studioCopy('media_fit.cover', {}, 'Cobrir') },
    { value: 'contain', label: studioCopy('media_fit.contain', {}, 'Conter') },
    { value: 'auto', label: studioCopy('media_fit.auto', {}, 'Tamanho original') },
  ]
  const backgroundPositionOptions = [
    { value: 'center center', label: studioCopy('media_position.center_center', {}, 'Centro') },
    { value: 'top center', label: studioCopy('media_position.top_center', {}, 'Topo ao centro') },
    { value: 'top left', label: studioCopy('media_position.top_left', {}, 'Topo à esquerda') },
    { value: 'top right', label: studioCopy('media_position.top_right', {}, 'Topo à direita') },
    { value: 'bottom center', label: studioCopy('media_position.bottom_center', {}, 'Base ao centro') },
    { value: '0% 100%', label: studioCopy('media_position.bottom_left', {}, 'Base à esquerda') },
    { value: '100% 100%', label: studioCopy('media_position.bottom_right', {}, 'Base à direita') },
  ]
  const imagePositionOptions = [
    { value: 'center center', label: studioCopy('media_position.center_center', {}, 'Centro') },
    { value: 'top center', label: studioCopy('media_position.top', {}, 'Topo') },
    { value: 'bottom center', label: studioCopy('media_position.bottom', {}, 'Base') },
    { value: 'center left', label: studioCopy('media_position.left', {}, 'Esquerda') },
    { value: 'center right', label: studioCopy('media_position.right', {}, 'Direita') },
    { value: '0% 0%', label: studioCopy('media_position.top_left_corner', {}, 'Canto superior esquerdo') },
    { value: '100% 0%', label: studioCopy('media_position.top_right_corner', {}, 'Canto superior direito') },
    { value: '0% 100%', label: studioCopy('media_position.bottom_left_corner', {}, 'Canto inferior esquerdo') },
    { value: '100% 100%', label: studioCopy('media_position.bottom_right_corner', {}, 'Canto inferior direito') },
  ]
  const canvasSurfaceOptions = [
    { value: 'content', label: studioCopy('surfaces.content', {}, 'Corpo da proposta') },
    { value: 'first_page_header_html', label: studioCopy('surfaces.first_page_header_html', {}, 'Cabeçalho da primeira página') },
    { value: 'default_header_html', label: studioCopy('surfaces.default_header_html', {}, 'Cabeçalho padrão') },
    { value: 'footer_html', label: studioCopy('surfaces.footer_html', {}, 'Rodapé') },
  ]
  const canvasContentScopeOptions = [
    { value: 'first', label: studioCopy('page_scopes.first', {}, 'Primeira página') },
    { value: 'all', label: studioCopy('page_scopes.all', {}, 'Todas as páginas') },
    { value: 'following', label: studioCopy('page_scopes.following', {}, 'Páginas seguintes') },
    { value: 'specific', label: studioCopy('page_scopes.specific', {}, 'Página específica') },
  ]
  const blockKindOptions = [
    { value: 'rich_text', label: studioCopy('block_kinds.rich_text', {}, 'Conteúdo livre') },
    { value: 'image', label: studioCopy('block_kinds.image', {}, 'Imagem') },
    { value: 'chart_snapshot', label: studioCopy('block_kinds.chart_snapshot', {}, 'Gráfico / captura') },
    { value: 'stamp', label: studioCopy('block_kinds.stamp', {}, 'Carimbo / selo') },
    { value: 'signature', label: studioCopy('block_kinds.signature', {}, 'Assinatura') },
    { value: 'qr_code', label: studioCopy('block_kinds.qr_code', {}, 'Código QR') },
  ]
  const textAlignmentOptions = [
    { value: 'left', label: studioCopy('text_align.left', {}, 'Esquerda') },
    { value: 'center', label: studioCopy('text_align.center', {}, 'Centro') },
    { value: 'right', label: studioCopy('text_align.right', {}, 'Direita') },
    { value: 'justify', label: studioCopy('text_align.justify', {}, 'Justificado') },
  ]
  const signatureLineStyleOptions = [
    { value: 'solid', label: studioCopy('signature_line_styles.solid', {}, 'Contínua') },
    { value: 'dashed', label: studioCopy('signature_line_styles.dashed', {}, 'Tracejada') },
  ]
  const signatureAlignOptions = [
    { value: 'left', label: studioCopy('signature_align.left', {}, 'Esquerda') },
    { value: 'center', label: studioCopy('signature_align.center', {}, 'Centro') },
    { value: 'right', label: studioCopy('signature_align.right', {}, 'Direita') },
  ]
  const qrErrorCorrectionOptions = [
    { value: 'low', label: studioCopy('qr_error_correction.low', {}, 'Baixa · QR mais simples') },
    { value: 'medium', label: studioCopy('qr_error_correction.medium', {}, 'Média · uso geral') },
    { value: 'quartile', label: studioCopy('qr_error_correction.quartile', {}, 'Alta · impressão exigente') },
    { value: 'high', label: studioCopy('qr_error_correction.high', {}, 'Máxima · maior redundância') },
  ]
  const chartTypeOptions = [
    { value: 'bar', label: studioCopy('chart_types.bar', {}, 'Barras') },
    { value: 'line', label: studioCopy('chart_types.line', {}, 'Linha') },
    { value: 'doughnut', label: studioCopy('chart_types.doughnut', {}, 'Anel') },
  ]
  const canvasLayoutPresets = [
    {
      key: 'hero',
      label: studioCopy('canvas_layout_presets.hero.label', {}, 'Capa'),
      description: studioCopy('canvas_layout_presets.hero.description', {}, 'Faixa superior ampla para capa.'),
      values: { x: 0, y: 0, width: 100, min_height: 140, padding: 24, border_radius: 28 },
    },
    {
      key: 'badge',
      label: studioCopy('canvas_layout_presets.badge.label', {}, 'Selo'),
      description: studioCopy('canvas_layout_presets.badge.description', {}, 'Indicador destacado no canto.'),
      values: { x: 68, y: 6, width: 26, min_height: 24, padding: 10, border_radius: 999 },
    },
    {
      key: 'sidebar',
      label: studioCopy('canvas_layout_presets.sidebar.label', {}, 'Lateral'),
      description: studioCopy('canvas_layout_presets.sidebar.description', {}, 'Bloco vertical lateral para destaques.'),
      values: { x: 68, y: 16, width: 28, min_height: 180, padding: 18, border_radius: 20 },
    },
    {
      key: 'callout',
      label: studioCopy('canvas_layout_presets.callout.label', {}, 'Destaque'),
      description: studioCopy('canvas_layout_presets.callout.description', {}, 'Destaque intermédio dentro do conteúdo.'),
      values: { x: 8, y: 18, width: 84, min_height: 96, padding: 18, border_radius: 22 },
    },
  ]
  const canvasShadowPresets = [
    { value: 'none', label: studioCopy('shadow_presets.none', {}, 'Sem sombra'), css: 'none' },
    { value: 'soft', label: studioCopy('shadow_presets.soft', {}, 'Sombra suave'), css: '0 14px 32px rgba(15, 23, 42, 0.10)' },
    { value: 'elevated', label: studioCopy('shadow_presets.elevated', {}, 'Sombra profunda'), css: '0 22px 55px rgba(15, 23, 42, 0.18)' },
    { value: 'stamp', label: studioCopy('shadow_presets.stamp', {}, 'Carimbo impresso'), css: '0 10px 22px rgba(20, 61, 55, 0.22)' },
    { value: 'glow', label: studioCopy('shadow_presets.glow', {}, 'Realce dourado'), css: '0 0 0 6px rgba(217, 176, 95, 0.16), 0 20px 45px rgba(15, 23, 42, 0.16)' },
  ]

  return {
    backgroundFitOptions, backgroundPositionOptions, imagePositionOptions, canvasSurfaceOptions, canvasContentScopeOptions,
    blockKindOptions, textAlignmentOptions, signatureLineStyleOptions, signatureAlignOptions,
    qrErrorCorrectionOptions, chartTypeOptions, canvasLayoutPresets, canvasShadowPresets,
  }
}
