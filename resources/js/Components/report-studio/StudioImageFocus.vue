<script setup>
import { computed, ref } from 'vue'
import { imagePositionCoordinates, imagePositionStringFromCoordinates, mediaObjectFit } from '@/Support/report-studio-image-position.mjs'
import { safeCssPositionValue, safePreviewMediaUrl } from '@/Support/report-studio-preview-safety.mjs'

const props = defineProps({
  source: { type: String, required: true },
  alt: { type: String, required: true },
  fit: { type: String, default: 'contain' },
})
const position = defineModel({ type: String })
const draft = ref(null)
const placement = computed(() => draft.value ?? safeCssPositionValue(position.value))
const point = computed(() => imagePositionCoordinates(placement.value))
const image = computed(() => safePreviewMediaUrl(props.source))
let gesture = null

function start(event) {
  if (!event.isPrimary || event.button !== 0 || gesture) return
  const control = event.currentTarget
  const rect = control.getBoundingClientRect()
  if (!rect.width || !rect.height) return
  gesture = { pointer: event.pointerId, control, rect, image: image.value }
  control.focus({ preventScroll: true })
  control.setPointerCapture(event.pointerId)
  move(event)
}

function move(event) {
  if (gesture?.pointer !== event.pointerId) return
  const { rect } = gesture
  draft.value = imagePositionStringFromCoordinates(
    (event.clientX - rect.left) * 100 / rect.width,
    (event.clientY - rect.top) * 100 / rect.height,
  )
}

function end(event, accept = false) {
  if (!gesture || (event && event.pointerId !== gesture.pointer)) return
  if (accept && image.value === gesture.image) {
    move(event)
    position.value = draft.value
  }
  const { control, pointer } = gesture
  gesture = null
  draft.value = null
  if (control.hasPointerCapture(pointer)) control.releasePointerCapture(pointer)
}
</script>

<template>
  <fieldset v-if="image" class="studio-focus">
    <legend>Foco da imagem</legend>
    <div tabindex="-1" class="crop" @pointerdown.prevent.stop="start" @pointermove="move" @pointerup="end($event, true)"
      @lostpointercapture="end" @pointercancel="end" @keydown.esc="end(null)">
      <img :src="image" :alt="alt" draggable="false" :style="{ objectFit: mediaObjectFit(fit), objectPosition: placement }" />
      <span :style="{ left: point.x + '%', top: point.y + '%' }" />
    </div>
    <p>Arraste o ponto ou use as setas nos controlos para ajustar o recorte.</p>
    <label>Horizontal <span>{{ point.x }}%</span>
      <RangeInput type="range" :value="point.x" :aria-valuetext="point.x + '%'" aria-label="Foco horizontal"
        @update:model-value="position = imagePositionStringFromCoordinates($event, point.y)" />
    </label>
    <label>Vertical <span>{{ point.y }}%</span>
      <RangeInput type="range" :value="point.y" :aria-valuetext="point.y + '%'" aria-label="Foco vertical"
        @update:model-value="position = imagePositionStringFromCoordinates(point.x, $event)" />
    </label>
    <button type="button" class="ds-button ds-button-secondary" @click="position = 'center center'">Centrar imagem</button>
  </fieldset>
</template>

<style scoped>
.studio-focus { min-width: 0; container-type: inline-size; font-size: var(--type-body); }
legend { font-weight: 600; margin-bottom: 8px; }
.crop {
  height: clamp(128px, 56cqi, 240px);
  position: relative;
  overflow: hidden;
  cursor: crosshair;
  touch-action: none;
  border: 1px solid var(--pl-line);
  background: var(--paper) var(--studio-checker);
}
.crop img { display: block; width: 100%; height: 100%; pointer-events: none; }
.crop span {
  pointer-events: none;
  position: absolute;
  transform: translate(-50%, -50%);
  width: 20px;
  height: 20px;
  border: 2px solid var(--paper);
  border-radius: 50%;
  background: var(--action);
  box-shadow: 0 0 0 1px var(--ink);
}
p { margin-block: 8px; color: var(--pl-muted); font-size: var(--type-caption); }
label { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 4px; }
label span { font-variant-numeric: tabular-nums; }
input { width: 100%; grid-column: span 2; min-height: 32px; }
button { margin-top: 8px; }
</style>
