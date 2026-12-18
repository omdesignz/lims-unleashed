<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { ArrowDown, ArrowUp, GripVertical, LayoutDashboard } from '@lucide/vue'
import { animate, stagger } from 'motion'
import { dropIndex, moveBlock, moveBlockTo, normalizeOrder, positionAnnouncement, sameOrder } from '@/Support/dashboardLayout'
import { animateEntrance, animateReflow, prefersReducedMotion, springs } from '@/Support/motion'

/**
 * A dashboard whose blocks a person can put in their own order: by dragging a
 * block's grip, or with its "move" buttons (keyboard and screen readers).
 * Each block is a named slot; the page decides how the order is saved.
 */
const props = defineProps({
  /** @type {{ key: string, label: string, wide?: boolean }[]} the blocks shown now, in default order */
  blocks: { type: Array, required: true },
  order: { type: Array, default: () => [] },
  editing: { type: Boolean, default: false },
  /** The dashboard's name, read with the arranging controls. */
  label: { type: String, required: true },
  columns: { type: Number, default: 1 },
  resettable: { type: Boolean, default: true },
  customised: { type: Boolean, default: false },
  error: { type: String, default: '' },
})

const emit = defineEmits(['update:editing', 'reorder', 'reset'])

const uid = useId()
const grid = ref(null)
const arrangeButton = ref(null)
const doneButton = ref(null)
const editBar = ref(null)

const keys = computed(() => props.blocks.map((block) => block.key))
const blockByKey = computed(() => Object.fromEntries(props.blocks.map((block) => [block.key, block])))
const current = ref(normalizeOrder(props.order, keys.value))

// An order changed elsewhere (another control, the server) travels into place too.
watch(() => [props.order, keys.value], () => {
  if (dragging.value) return
  const next = normalizeOrder(props.order, keys.value)
  if (sameOrder(next, current.value)) return
  animateReflow(blockElements, async () => {
    current.value = next
    await nextTick()
  })
}, { deep: true })

const blockElements = () => [...(grid.value?.querySelectorAll(':scope > [data-block]') ?? [])]
const blockElement = (key) => blockElements().find((element) => element.dataset.block === key)

// --- Announcements ---------------------------------------------------------

const announcement = ref('')
let announceTimer = null

/** One polite message per move, set after a pause so a refocus does not swallow it. */
function announce(message) {
  announcement.value = ''
  clearTimeout(announceTimer)
  announceTimer = setTimeout(() => { announcement.value = message }, 500)
}

// --- Arranging mode --------------------------------------------------------

async function setEditing(value) {
  if (value === props.editing) return
  await animateReflow(blockElements, async () => {
    emit('update:editing', value)
    await nextTick()
  })

  if (value) {
    doneButton.value?.focus({ preventScroll: true })
    animateEntrance(editBar.value)
    const bars = grid.value?.querySelectorAll('.pl-dash-handlebar')
    if (bars?.length && !prefersReducedMotion()) {
      animate(bars, { opacity: [0, 1], y: [-4, 0] }, { ...springs.snappy, delay: stagger(0.03) })
    }
  } else {
    arrangeButton.value?.focus({ preventScroll: true })
  }
}

/**
 * Escape cancels a drag, or ends arranging. It listens on the document because
 * a pointer drag leaves focus on the page; open dialogs and menus keep theirs.
 */
function onDocumentKeydown(event) {
  if (event.key !== 'Escape' || event.defaultPrevented) return
  if (dragging.value) {
    event.preventDefault()
    finishDrag(false)
    return
  }
  if (event.target instanceof Element && event.target.closest('[role="dialog"], [role="menu"], [role="listbox"], .ds-floating-panel')) return
  event.preventDefault()
  setEditing(false)
}

watch(() => props.editing, (editing) => {
  if (editing) document.addEventListener('keydown', onDocumentKeydown)
  else document.removeEventListener('keydown', onDocumentKeydown)
})

async function reset() {
  const defaults = [...keys.value]
  await animateReflow(blockElements, async () => {
    current.value = defaults
    await nextTick()
  })
  emit('reset')
  announce('Ordem inicial reposta.')
}

// --- Moving with buttons ---------------------------------------------------

async function move(key, offset) {
  const next = moveBlock(current.value, key, offset)
  if (sameOrder(next, current.value)) return
  const direction = offset < 0 ? 'up' : 'down'

  await animateReflow(blockElements, async () => {
    current.value = next
    await nextTick()
  }, { beforeAnimate: () => blockElement(key)?.scrollIntoView({ block: 'nearest' }) })

  // Focus stays on the button pressed, or on its pair once it reaches the end.
  const block = blockElement(key)
  const pressed = block?.querySelector(`[data-move="${direction}"]`)
  const other = block?.querySelector(`[data-move="${direction === 'up' ? 'down' : 'up'}"]`)
  ;(pressed && !pressed.disabled ? pressed : other)?.focus({ preventScroll: true })

  emit('reorder', next)
  announce(positionAnnouncement(blockByKey.value[key].label, next, key))
}

// --- Moving with the pointer ------------------------------------------------

const dragging = ref(null)
const marker = ref(null)
let frame = 0
let lastFrameTime = 0

function startDrag(event, key) {
  if (event.button !== 0 || dragging.value || !props.editing) return
  const item = blockElement(key)
  if (!item) return
  event.preventDefault()

  const handle = event.currentTarget
  handle.setPointerCapture?.(event.pointerId)
  dragging.value = {
    key,
    handle,
    item,
    pointerId: event.pointerId,
    startX: event.clientX,
    startY: event.clientY,
    startScroll: window.scrollY,
    x: event.clientX,
    y: event.clientY,
    index: null,
  }

  document.documentElement.classList.add('is-dragging-block')
  document.addEventListener('pointermove', onPointerMove)
  document.addEventListener('pointerup', onPointerUp)
  document.addEventListener('pointercancel', onPointerCancel)
  handle.addEventListener('lostpointercapture', onLostCapture)
  lastFrameTime = performance.now()
  frame = requestAnimationFrame(autoscroll)
}

function follow() {
  const drag = dragging.value
  if (!drag) return
  const dx = drag.x - drag.startX
  const dy = drag.y - drag.startY + (window.scrollY - drag.startScroll)
  drag.item.style.translate = `${dx}px ${dy}px`
  locateDrop()
}

/** The landing place, from layout boxes rather than what is painted under the pointer. */
function locateDrop() {
  const drag = dragging.value
  const container = grid.value
  if (!drag || !container) return

  const box = container.getBoundingClientRect()
  const pointer = {
    x: Math.min(Math.max(drag.x - box.left, 0), box.width),
    y: Math.min(Math.max(drag.y - box.top, 0), box.height),
  }
  const others = blockElements().filter((element) => element !== drag.item)
  const slots = others.map((element) => ({ left: element.offsetLeft, top: element.offsetTop, width: element.offsetWidth, height: element.offsetHeight }))
  const index = dropIndex(pointer, slots)
  const ownIndex = current.value.indexOf(drag.key)

  drag.index = index
  marker.value = index === ownIndex ? null : markerFor(slots, index, box.width)
}

function markerFor(slots, index, width) {
  const gap = parseFloat(getComputedStyle(grid.value).rowGap) || 24
  const target = slots[index]
  const previous = slots[index - 1]

  if (target && previous && previous.top === target.top) {
    return { left: (previous.left + previous.width + target.left) / 2 - 1, top: target.top, width: 2, height: target.height }
  }
  if (target) {
    return { left: target.left, top: target.top - gap / 2 - 1, width: target.width, height: 2 }
  }
  if (previous && previous.left + previous.width + gap < width - 1) {
    return { left: previous.left + previous.width + gap / 2 - 1, top: previous.top, width: 2, height: previous.height }
  }
  return previous ? { left: previous.left, top: previous.top + previous.height + gap / 2 - 1, width: previous.width, height: 2 } : null
}

/** Scrolls the page while the pointer rests near the top or bottom edge. */
function autoscroll(now) {
  const drag = dragging.value
  if (!drag) return
  const elapsed = Math.min(now - lastFrameTime, 48)
  lastFrameTime = now

  const top = document.querySelector('.pl-top')?.getBoundingClientRect().bottom ?? 0
  const zone = Math.min(96, window.innerHeight / 4)
  let speed = 0
  if (drag.y < top + zone) speed = -(top + zone - drag.y) / zone
  else if (drag.y > window.innerHeight - zone) speed = (drag.y - (window.innerHeight - zone)) / zone

  if (speed) {
    window.scrollBy(0, Math.max(-1.5, Math.min(1.5, speed)) * 0.9 * elapsed)
    follow()
  }
  frame = requestAnimationFrame(autoscroll)
}

function onPointerMove(event) {
  const drag = dragging.value
  if (!drag || event.pointerId !== drag.pointerId) return
  drag.x = event.clientX
  drag.y = event.clientY
  follow()
}

function onPointerUp(event) {
  if (dragging.value && event.pointerId === dragging.value.pointerId) finishDrag(true)
}

function onPointerCancel(event) {
  if (dragging.value && event.pointerId === dragging.value.pointerId) finishDrag(false)
}

function onLostCapture() {
  if (dragging.value) finishDrag(true)
}

function stopListening(drag) {
  cancelAnimationFrame(frame)
  document.documentElement.classList.remove('is-dragging-block')
  document.removeEventListener('pointermove', onPointerMove)
  document.removeEventListener('pointerup', onPointerUp)
  document.removeEventListener('pointercancel', onPointerCancel)
  drag?.handle.removeEventListener('lostpointercapture', onLostCapture)
}

async function finishDrag(commit) {
  const drag = dragging.value
  if (!drag) return
  stopListening(drag)
  marker.value = null

  const next = commit && drag.index !== null ? moveBlockTo(current.value, drag.key, drag.index) : current.value
  const changed = !sameOrder(next, current.value)

  await animateReflow(blockElements, async () => {
    drag.item.style.translate = ''
    dragging.value = null
    if (changed) current.value = next
    await nextTick()
  }, { beforeAnimate: () => blockElement(drag.key)?.scrollIntoView({ block: 'nearest' }) })

  if (changed) {
    emit('reorder', next)
    announce(positionAnnouncement(blockByKey.value[drag.key].label, next, drag.key))
  } else if (!commit) {
    announce('Movimento cancelado.')
  }
}

onBeforeUnmount(() => {
  clearTimeout(announceTimer)
  document.removeEventListener('keydown', onDocumentKeydown)
  if (dragging.value) {
    dragging.value.item.style.translate = ''
    stopListening(dragging.value)
  }
})
</script>

<template>
  <div class="pl-dash" :data-editing="editing ? '' : undefined">
    <div class="pl-dash-bar">
      <button v-if="!editing" ref="arrangeButton" type="button" class="pl-dash-toggle" @click="setEditing(true)">
        <LayoutDashboard aria-hidden="true" />Organizar painel
      </button>
      <div v-else ref="editBar" class="pl-dash-editbar" role="group" :aria-label="`Organizar ${label}`" :aria-describedby="`${uid}-help`">
        <p :id="`${uid}-help`" class="pl-dash-help">Arraste um bloco pela pega ou use as setas. A ordem fica guardada na sua conta.</p>
        <div class="pl-dash-editactions">
          <button v-if="resettable" type="button" class="ds-button ds-button-secondary" :disabled="!customised && sameOrder(current, keys)" @click="reset">Repor ordem inicial</button>
          <button ref="doneButton" type="button" class="ds-button ds-button-primary" @click="setEditing(false)">Concluído</button>
        </div>
      </div>
    </div>

    <p v-if="error" class="pl-banner pl-banner-bad" role="alert">{{ error }}</p>

    <div ref="grid" class="pl-dash-grid" :data-columns="columns">
      <section
        v-for="(key, index) in current"
        :key="key"
        class="pl-dash-block"
        :data-block="key"
        :data-wide="blockByKey[key]?.wide ? '' : undefined"
        :data-lifted="dragging?.key === key ? '' : undefined"
        :aria-label="editing ? blockByKey[key]?.label : undefined"
      >
        <div v-if="editing" class="pl-dash-handlebar">
          <span class="pl-dash-handle" aria-hidden="true" :title="`Arrastar ${blockByKey[key]?.label}`" @pointerdown="startDrag($event, key)"><GripVertical /></span>
          <span class="pl-dash-name">{{ blockByKey[key]?.label }}</span>
          <span class="pl-dash-place pl-num" aria-hidden="true">{{ index + 1 }}/{{ current.length }}</span>
          <button type="button" class="ds-icon-button" data-move="up" :aria-label="`Mover ${blockByKey[key]?.label} para cima`" :disabled="index === 0" @click="move(key, -1)"><ArrowUp aria-hidden="true" /></button>
          <button type="button" class="ds-icon-button" data-move="down" :aria-label="`Mover ${blockByKey[key]?.label} para baixo`" :disabled="index === current.length - 1" @click="move(key, 1)"><ArrowDown aria-hidden="true" /></button>
        </div>
        <div class="pl-dash-content" :inert="editing ? '' : undefined">
          <slot :name="key" />
        </div>
      </section>
      <div
        v-if="marker"
        class="pl-dash-drop"
        aria-hidden="true"
        :style="{ left: `${marker.left}px`, top: `${marker.top}px`, width: `${marker.width}px`, height: `${marker.height}px` }"
      />
    </div>

    <p class="sr-only" role="status">{{ announcement }}</p>
  </div>
</template>
