<script setup>
import { nextTick, onBeforeUnmount, ref } from 'vue'
import { studioBlockStyle, studioOverlayStyle } from '@/Support/report-studio-preview-html.mjs'
import { Lock, Move, MoveDiagonal2 } from '@lucide/vue'
import { studioBlockDrag } from '@/Composables/useStudioBlocks.mjs'

const selected = defineModel({ type: String, default: null })
const props = defineProps({
  blocks: { type: Array, required: true },
  canvas: { type: Object, required: true },
  content: { type: Function, required: true },
  interpolate: { type: Function, required: true },
  shadow: Function,
  grid: { type: Number, required: true },
  disabled: Boolean,
})

const root = ref(null)
const guides = ref({})
let drag = null
let frame = null

function start(event, block, resize) {
  if (props.disabled || block.is_locked || drag || !event.isPrimary || event.button !== 0) return
  const handle = event.currentTarget
  const surface = handle.closest('[data-canvas-surface]')
  const { width, height } = surface.getBoundingClientRect()
  if (!width || !height) return
  const origin = {
    x: Number(block.x || 0), y: Number(block.y || 0),
    width: Number(block.width || 100), min_height: Number(block.min_height || 0),
  }
  selected.value = block.id
  handle.focus({ preventScroll: true })
  handle.setPointerCapture(event.pointerId)
  const position = studioBlockDrag({
    resize, origin, width, height, grid: props.grid,
    scale: Number(getComputedStyle(surface).getPropertyValue('--studio-zoom')) || 1,
    peers: props.blocks.filter(other => other.id !== block.id && !other.is_hidden),
  })
  drag = { block, origin, position, pointer: event.pointerId, x: event.clientX, y: event.clientY, handle }
}

function update() {
  frame = null
  const result = drag.position(drag.dx, drag.dy, drag.free)
  Object.assign(drag.block, result.values)
  guides.value = result.guides
}

function move(event) {
  if (drag?.pointer !== event.pointerId) return
  drag.dx = event.clientX - drag.x
  drag.dy = event.clientY - drag.y
  drag.free = event.altKey
  if (frame === null) frame = requestAnimationFrame(update)
}

function finish(event, cancel = false) {
  if (!drag || (event && event.pointerId !== drag.pointer)) return
  if (frame !== null) cancelAnimationFrame(frame)
  if (cancel) Object.assign(drag.block, drag.origin)
  else if (frame !== null) update()
  frame = null
  const { handle, pointer } = drag
  drag = null
  guides.value = {}
  if (handle.hasPointerCapture(pointer)) handle.releasePointerCapture(pointer)
}

function keyboard(event, block) {
  if (props.disabled || event.defaultPrevented || event.isComposing || event.altKey) return
  if (drag) {
    if (event.key === 'Escape') {
      event.preventDefault()
      finish(null, true)
    }
    return
  }

  const key = event.key.toLowerCase()
  if (event.metaKey || event.ctrlKey) {
    if (key !== 'd') return
    event.preventDefault()
    const copy = props.canvas.duplicate(block)
    nextTick(() => {
      const controls = root.value?.querySelectorAll('[data-move]') ?? []
      Array.from(controls).find(handle => handle.dataset.move === copy.id)?.focus()
    })
    return
  }
  selected.value = block.id
  if (key === 'l') {
    event.preventDefault()
    if (!event.repeat) block.is_locked = !block.is_locked
    return
  }
  if (block.is_locked) return
  if (key === '[' || key === ']') {
    event.preventDefault()
    props.canvas.layer(key === '[' ? -1 : 1)
    return
  }

  if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return
  event.preventDefault()
  const horizontal = key === 'arrowleft' || key === 'arrowright'
  const direction = key === 'arrowleft' || key === 'arrowup' ? -1 : 1
  const resize = event.shiftKey || event.target.hasAttribute('data-resize')
  const step = props.grid || 1
  if (resize && !horizontal) {
    block.min_height = Math.max(0, Math.min(4000, Number(block.min_height || 0) + direction * Math.max(8, step * 4)))
  } else {
    const field = resize ? 'width' : horizontal ? 'x' : 'y'
    const limit = horizontal ? 100 - Number(resize ? block.x || 0 : block.width || 100) : 100
    block[field] = Math.max(resize ? 5 : 0, Math.min(limit, Number(block[field] ?? (resize ? 100 : 0)) + direction * step))
  }
}

onBeforeUnmount(() => finish(null, true))
</script>

<template>
  <div ref="root" class="studio-objects" :inert="disabled" @pointermove="move" @pointerup="finish"
    @pointercancel="finish($event, true)" @lostpointercapture="finish($event, true)">
    <div v-if="guides.x != null" class="snap-guide vertical" :style="{ left: guides.x + '%' }" />
    <div v-if="guides.y != null" class="snap-guide horizontal" :style="{ top: guides.y + '%' }" />
    <div v-for="block in blocks" :key="block.id" class="studio-object" :data-block-id="block.id"
      :class="{ selected: selected === block.id }"
      :style="{ left: Number(block.x || 0) + '%', top: Number(block.y || 0) + '%', width: Number(block.width || 100) + '%',
        minHeight: Number(block.min_height || 0) + 'px', zIndex: Number(block.z_index ?? 10) }"
      @click.stop="selected = block.id">
      <div class="overflow-hidden" :style="studioBlockStyle(block, props)">
        <div v-if="block.overlay_color" :style="studioOverlayStyle(block)" />
        <div class="relative z-10" v-html="content(block)" />
      </div>
      <div class="handles" :class="{ trailing: Number(block.x || 0) > 50, below: block.surface === 'header' }">
        <button type="button" class="move" :data-move="block.id"
          :aria-label="(block.is_locked ? 'Desbloquear ' : 'Mover ') + (block.title || 'bloco')"
          :title="block.is_locked ? 'Desbloquear' : 'Arraste ou use as setas. Com Shift, ajuste o tamanho.'"
          :aria-pressed="selected === block.id" @keydown="keyboard($event, block)" @focus="selected = block.id"
          @click="block.is_locked && (block.is_locked = false)" @pointerdown.stop.prevent="start($event, block, false)">
          <component :is="block.is_locked ? Lock : Move" aria-hidden="true" />
        </button>
        <button v-if="!block.is_locked" type="button" class="resize" data-resize
          :aria-label="'Redimensionar ' + (block.title || 'bloco')" title="Redimensionar com as setas ou por arrasto"
          @keydown="keyboard($event, block)" @focus="selected = block.id" @pointerdown.stop.prevent="start($event, block, true)">
          <MoveDiagonal2 aria-hidden="true" />
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.studio-objects { display: contents; }
.studio-object { position: absolute; }
.handles { position: absolute; left: 0; bottom: 100%; display: flex; width: max-content; opacity: 0; pointer-events: none; }
.handles.trailing { left: auto; right: 0; }
.handles.below { bottom: auto; top: 100%; }
.studio-object:is(.selected, :focus-within, :hover) { outline: calc(2px / var(--studio-zoom)) solid var(--action); }
.handles button {
  display: grid;
  place-items: center;
  width: calc(32px / var(--studio-zoom));
  height: calc(32px / var(--studio-zoom));
  background: var(--action);
  color: var(--paper);
  border: calc(1px / var(--studio-zoom)) solid var(--paper);
  padding: 0;
  touch-action: none;
}
.studio-object:is(.selected, :focus-within, :hover) .handles { opacity: 1; pointer-events: auto; }
.handles button:focus-visible { outline: calc(2px / var(--studio-zoom)) solid var(--paper); outline-offset: calc(-4px / var(--studio-zoom)); }
.handles button svg { width: 50%; height: 50%; }
.move { cursor: grab; }
.move:active { cursor: grabbing; }
.resize { cursor: se-resize; }
.snap-guide { position: absolute; pointer-events: none; z-index: 1000; background: var(--action); }
.vertical { top: 0; bottom: 0; width: calc(1px / var(--studio-zoom)); }
.horizontal { left: 0; right: 0; height: calc(1px / var(--studio-zoom)); }
</style>
