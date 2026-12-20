<script setup>
import { code128Svg, fillLabelPlaceholders, qrCodeSvg } from '@/Support/label-codes.mjs'
import { labelParts, labelTextBox } from '@/Support/label-layout.mjs'
import { computed, nextTick, onMounted, ref, watch } from 'vue'

/**
 * A label as it prints, at a chosen scale: the same boxes, in millimetres, as
 * the print sheet (`PDFs/labels/sheet`). With `movable`, the codes and the
 * logo can be dragged, or moved half a millimetre at a time with the arrows.
 */
const props = defineProps({
  label: { type: Object, required: true },
  /** Values for the {placeholders} of the text and the codes. */
  values: { type: Object, default: () => ({}) },
  /** Screen pixels per millimetre; 3.78 is the label's real size on a 96 dpi screen. */
  scale: { type: Number, default: 3.78 },
  /** Accessible name; the drawing itself is decorative. */
  title: { type: String, default: '' },
  /** Shown faintly while the label has no text; never printed. */
  emptyText: { type: String, default: '' },
  movable: { type: Boolean, default: false },
})
const emit = defineEmits(['move', 'overflow'])

const REAL_PX_PER_MM = 96 / 25.4
const STEP = 0.5

const millimetres = (value, fallback) => {
  const number = Number(value)

  return Number.isFinite(number) && number > 0 ? number : fallback
}

const width = computed(() => millimetres(props.label.width, 50))
const height = computed(() => millimetres(props.label.height, 25))
const px = (mm) => `${(mm * props.scale).toFixed(2)}px`
const boxStyle = (box) => ({ left: px(box.left), top: px(box.top), width: px(box.width), height: px(box.height) })

// Text and border are set in print pixels; they shrink and grow with the label.
const zoom = computed(() => props.scale / REAL_PX_PER_MM)

const frameStyle = computed(() => ({
  width: px(width.value),
  height: px(height.value),
  background: props.label.background_color || '#ffffff',
  color: props.label.text_color || '#000000',
}))
const borderStyle = computed(() => ({
  border: `${Math.max(1, Number(props.label.border_width) * zoom.value).toFixed(2)}px solid ${props.label.border_color || '#000000'}`,
}))

const parts = computed(() => labelParts(props.label))
const textStyle = computed(() => ({
  ...boxStyle(labelTextBox(props.label)),
  fontSize: `${(millimetres(props.label.font_size, 12) * zoom.value).toFixed(2)}px`,
  textAlign: props.label.text_alignment || 'center',
}))
const text = computed(() => fillLabelPlaceholders(props.label.content || '', props.values))

const qrContent = computed(() => fillLabelPlaceholders(props.label.qr_code_content || '{qr_content}', props.values))
const qrMarkup = computed(() => (parts.value.qr && !/\{[a-z_]+\}/.test(qrContent.value) ? qrCodeSvg(qrContent.value) : null))
const barcodeContent = computed(() => fillLabelPlaceholders(props.label.barcode_content || '{barcode_content}', props.values))
const barcodeMarkup = computed(() => (parts.value.barcode && !/\{[a-z_]+\}/.test(barcodeContent.value) ? code128Svg(barcodeContent.value) : null))

// --- Does the text fit? Only the browser knows how it wraps. ---
const textElement = ref(null)
const measure = () => nextTick(() => {
  const element = textElement.value
  if (element) emit('overflow', element.scrollHeight > element.clientHeight + 2 || element.scrollWidth > element.clientWidth + 2)
})
watch([text, textStyle], measure)
onMounted(() => document.fonts?.ready.then(measure) ?? measure())

// --- Moving a part ---
const fields = { qr: 'qr_code_position', barcode: 'barcode_position', logo: 'logo_position' }
const names = { qr: 'Código QR', barcode: 'Código de barras', logo: 'Logótipo' }
let grabbed = null

function move(key, left, top) {
  const part = parts.value[key]
  const within = (value, most) => Math.round(Math.max(0, Math.min(value, most)) / STEP) * STEP
  emit('move', fields[key], { left: within(left, width.value - part.width), top: within(top, height.value - part.height) })
}
function grab(event, key) {
  if (!props.movable) return
  event.currentTarget.setPointerCapture(event.pointerId)
  grabbed = { key, x: event.clientX, y: event.clientY, left: parts.value[key].left, top: parts.value[key].top }
}
function drag(event) {
  if (grabbed) move(grabbed.key, grabbed.left + (event.clientX - grabbed.x) / props.scale, grabbed.top + (event.clientY - grabbed.y) / props.scale)
}
function nudge(event, key) {
  const step = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] }[event.key]
  if (!props.movable || !step) return
  event.preventDefault()
  move(key, parts.value[key].left + step[0], parts.value[key].top + step[1])
}
</script>

<template>
  <div class="label-preview" :style="frameStyle" :role="movable ? 'group' : 'img'" :aria-label="title || `Etiqueta ${width} × ${height} mm`">
    <div ref="textElement" class="label-preview-text" :style="textStyle">
      <p v-if="text">{{ text }}</p>
      <p v-else-if="emptyText" class="label-preview-empty">{{ emptyText }}</p>
    </div>
    <component
      :is="movable ? 'button' : 'div'" v-for="(part, key) in parts" :key="key" :type="movable ? 'button' : undefined"
      class="label-preview-part" :class="{ 'label-preview-movable': movable }" :style="boxStyle(part)"
      :aria-label="movable ? `${names[key]}: arraste ou use as setas para mudar de lugar` : undefined"
      @pointerdown="grab($event, key)" @pointermove="drag" @pointerup="grabbed = null" @pointercancel="grabbed = null" @keydown="nudge($event, key)"
    >
      <img v-if="key === 'logo'" class="label-preview-logo" :src="label.logo_path" alt="" draggable="false">
      <span v-else-if="key === 'qr' ? qrMarkup : barcodeMarkup" class="label-preview-code" v-html="key === 'qr' ? qrMarkup : barcodeMarkup" />
      <span v-else class="label-preview-missing">{{ key === 'qr' ? 'QR' : barcodeContent }}</span>
    </component>
    <span v-if="Number(label.border_width) > 0" class="label-preview-border" :style="borderStyle" />
  </div>
</template>
