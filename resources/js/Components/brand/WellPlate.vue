<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useEventListener, useIntersectionObserver, useResizeObserver } from '@vueuse/core'
import { prefersReducedMotion } from '@/Support/motion.js'
import { dropShape, liquidRows, placeFor } from '@/Support/wellPlate.mjs'

/**
 * A microplate that covers its parent and fills its wells to draw a scene.
 * The next scene arrives as a flood of its own ground colour, well by well.
 *
 * Scene: { picture, ground, inks: { fill, soft, deep, signal, rim }, liquid }.
 * Colours are any CSS colour, so they follow the laboratory's own brand. The
 * liquid moves, takes drops and settles; drawing stops once everything rests.
 */
const props = defineProps({
  scene: { type: Object, required: true },
  place: { type: String, default: 'side' },
  /** Height in pixels taken by the text when the picture goes below it. */
  clear: { type: Function, default: () => 0 },
  /** Lets the pointer stir the wells and pipette drops. */
  lively: Boolean,
  /** Drops that fall by themselves once the first scene is filled. */
  drips: { type: Number, default: 0 },
})

const fillTime = 480
const floodTime = 320
const spill = 1.8
const canvas = ref(null)
let grid = null
let layer = null
let leaving = null
let flood = null
let swell = new Float32Array(0)
let surface = new Float32Array(0)
let speed = new Float32Array(0)
let falling = []
let ripples = []
let pointer = null
let frame = 0
let last = 0
let visible = false
let timers = []
let dripped = 0.2

const ease = (t) => 1 - (1 - t) ** 3
const clamp = (value) => Math.min(1, Math.max(0, value))

/** Resolves a CSS colour expression, custom properties included. */
function colour(value) {
  canvas.value.style.color = value
  const resolved = getComputedStyle(canvas.value).color
  canvas.value.style.color = ''
  return resolved
}

function measure() {
  const { width, height } = canvas.value.getBoundingClientRect()
  if (!width || !height) return false
  const pitch = Math.min(32, Math.max(15, width / 54))
  const cols = Math.ceil(width / pitch)
  const rows = Math.ceil(height / pitch)
  const ratio = Math.min(window.devicePixelRatio || 1, 2)
  if (grid?.cols !== cols || grid?.rows !== rows) {
    swell = new Float32Array(cols * rows)
    surface = new Float32Array(cols)
    speed = new Float32Array(cols)
    falling = []
    ripples = []
  }
  grid = { cols, rows, pitch, ratio, width, height, top: height - rows * pitch }
  canvas.value.width = Math.round(width * ratio)
  canvas.value.height = Math.round(height * ratio)
  return true
}

/** Lays out the current scene. `wait` says when each well starts to fill. */
function compose(wait) {
  const { cols, rows, pitch, top } = grid
  const scene = props.scene
  const area = placeFor(props.place, cols, rows, (props.clear() - top) / pitch, Boolean(scene.liquid))
  const inks = Object.fromEntries(Object.entries({ soft: scene.inks.fill, deep: scene.inks.fill, signal: scene.inks.fill, ...scene.inks })
    .map(([name, value]) => [name, colour(value)]))
  return {
    area, inks, ground: colour(scene.ground), liquid: scene.liquid ? colour(scene.liquid) : null,
    wells: scene.picture(cols, rows, area).map((well, index) => ({ ...well, start: wait(index % cols, Math.floor(index / cols)) })),
  }
}

function show() {
  leaving = null
  flood = null
  layer = compose(() => -Infinity)
  wake()
}

function open() {
  if (prefersReducedMotion()) return show()
  const now = performance.now()
  const { cols, rows } = grid
  layer = compose((x, y) => now + Math.hypot(x - cols * 0.75, y) * 24)
  wake()
  const { cx, cy, radius } = dropShape(cols, rows, layer.area)
  for (let drip = 0; drip < props.drips; drip++) {
    timers.push(setTimeout(() => layer?.liquid && release(cx - 0.5, cy + radius), 1250 + drip * 1150))
  }
}

function change(upwards) {
  if (!grid) return
  if (prefersReducedMotion() || !visible) return show()
  const now = performance.now()
  const { cols, rows } = grid
  const pace = 620 / rows
  const arrival = (x, y) => now + (upwards ? rows - 1 - y : y) * pace + Math.abs(Math.sin(x * 1.7)) * 90
  leaving = layer
  layer = compose((x, y) => arrival(x, y) + 240 + Math.abs(x - cols * 0.75) * 7)
  flood = { arrival, end: now + 620 + 90 + floodTime }
  falling = []
  wake()
}

function release(x, y) {
  falling.push({ x, y, speed: 0 })
  wake()
}

/** Lets one drop fall into the liquid, a little further along each time. */
function drip() {
  if (!layer?.liquid || leaving || falling.length > 8 || prefersReducedMotion()) return
  const { x, w } = layer.area
  dripped = (dripped + 0.381966) % 1
  release(x + dripped * (w - 1), Math.max(0, grid.rows - liquidRows - 9))
}

defineExpose({ drip })

function splash(x, force) {
  for (let near = -2; near <= 2; near++) {
    const at = Math.round(x) + near
    if (at >= 0 && at < grid.cols) speed[at] += force * (near === 0 ? -1 : Math.abs(near) === 1 ? -0.55 : 0.5)
  }
}

/** One 120th of a second of water: every column pulls on its neighbours. */
function flow() {
  const { cols } = grid
  let still = true
  for (let x = 0; x < cols; x++) {
    const left = surface[Math.max(0, x - 1)]
    const right = surface[Math.min(cols - 1, x + 1)]
    speed[x] = (speed[x] + (left + right - 2 * surface[x]) * 0.032 - surface[x] * 0.0022) * 0.986
  }
  for (let x = 0; x < cols; x++) {
    surface[x] += speed[x]
    if (Math.abs(surface[x]) > 0.012 || Math.abs(speed[x]) > 0.0012) still = false
  }
  return still
}

function wake() {
  if (!frame && visible && layer) {
    last = performance.now()
    frame = requestAnimationFrame(paint)
  }
}

/** Collects circles so that each colour is painted in one go. */
function brush(context) {
  const paths = new Map()
  return {
    dot(style, x, y, radius) {
      if (radius < 0.3) return
      if (!paths.has(style)) paths.set(style, new Path2D())
      const path = paths.get(style)
      path.moveTo(x + radius, y)
      path.arc(x, y, radius, 0, Math.PI * 2)
    },
    flush(method) {
      for (const [style, path] of paths) {
        const [name, alpha] = Array.isArray(style) ? style : [style, 1]
        context.globalAlpha = alpha
        context[method + 'Style'] = name
        context[method](path)
      }
      context.globalAlpha = 1
      paths.clear()
    },
  }
}

const strengths = new Map()
function faint(name, strength) {
  const key = name + strength
  if (!strengths.has(key)) strengths.set(key, [name, strength])
  return strengths.get(key)
}

function paintLayer(context, { wells, inks, liquid }, time) {
  const { cols, rows, pitch, top } = grid
  const well = pitch * 0.42
  const rims = brush(context)
  const dots = brush(context)
  const water = brush(context)
  let busy = false

  for (let index = 0; index < wells.length; index++) {
    const item = wells[index]
    const progress = clamp((time - item.start) / fillTime)
    if (progress < 1) busy = true
    if (!progress) continue
    const col = index % cols
    const row = Math.floor(index / cols)
    const x = (col + 0.5) * pitch
    const y = top + (row + 0.5) * pitch
    const grown = ease(progress)

    const depth = liquid ? row - (rows - liquidRows) + surface[col] + Math.cos(col * 0.42) * 0.35 : 0
    if (item.rim > 0.02) rims.dot(faint(inks.rim, Math.ceil(item.rim * grown * 5) / 5), x, y, well)
    if (depth > 0) {
      const level = row === rows - 1 ? spill : Math.min(spill, 0.16 + depth ** 1.6 * 0.17)
      water.dot(liquid, x, y, well * level * grown)
      continue
    }
    const stir = swell[index] * item.rim
    // Filled wells give way under the pointer; empty ones take some liquid.
    let level = item.level * grown
    level = level > 0.6 ? level - stir * 0.75 : level + stir
    if (liquid) {
      for (const bead of falling) level = Math.max(level, clamp(1.9 - Math.hypot(col - bead.x, (row - bead.y) * 0.8)) * 1.1)
    }
    dots.dot(inks[item.ink], x, y, well * level)
  }
  context.lineWidth = 1
  rims.flush('stroke')
  dots.flush('fill')
  water.flush('fill')
  return busy
}

function paint(time) {
  frame = 0
  const context = canvas.value?.getContext('2d')
  if (!context || !layer) return
  const { cols, rows, pitch, top, ratio, width, height } = grid
  const passed = Math.min(50, Math.max(0, time - last))
  last = time
  let busy = false

  for (const bead of falling) {
    bead.speed += passed * 0.00013
    bead.y += bead.speed * passed
  }
  falling = falling.filter((bead) => {
    if (bead.y < rows - liquidRows - 0.5) return true
    splash(bead.x, 0.34)
    return false
  })
  let still = true
  for (let step = 0; step < Math.max(1, Math.round(passed / 8.3)); step++) still = flow()
  if (!still || falling.length) busy = true

  ripples = ripples.filter((ripple) => time - ripple.start < 1500)
  if (ripples.length) busy = true
  for (let index = 0; index < swell.length; index++) {
    const col = index % cols
    const row = Math.floor(index / cols)
    let push = pointer ? Math.max(0, 1 - Math.hypot(col - pointer.x, row - pointer.y) / 4.6) * 0.95 : 0
    for (const ripple of ripples) {
      const age = (time - ripple.start) / 1500
      const away = Math.abs(Math.hypot(col - ripple.x, row - ripple.y) - age * 24)
      push = Math.max(push, Math.max(0, 1 - away / 2.2) * (1 - age) * 0.8)
    }
    swell[index] += (push - swell[index]) * (push > swell[index] ? 0.36 : 0.07)
    if (Math.abs(push - swell[index]) > 0.005) busy = true
    else swell[index] = push
  }

  context.setTransform(ratio, 0, 0, ratio, 0, 0)
  context.fillStyle = (leaving ?? layer).ground
  context.fillRect(0, 0, width, height)
  if (leaving) {
    paintLayer(context, leaving, time)
    const wave = brush(context)
    for (let row = 0; row < rows; row++) {
      for (let col = 0; col < cols; col++) {
        const level = ease(clamp((time - flood.arrival(col, row)) / floodTime)) * spill
        wave.dot(layer.ground, (col + 0.5) * pitch, top + (row + 0.5) * pitch, pitch * 0.42 * level)
      }
    }
    wave.flush('fill')
    busy = true
    if (time > flood.end) {
      leaving = null
      flood = null
    }
  }
  if (paintLayer(context, layer, time)) busy = true
  if (busy) wake()
}

function wellAt(event) {
  const box = canvas.value.getBoundingClientRect()
  return { x: (event.clientX - box.left) / grid.pitch - 0.5, y: (event.clientY - box.top - grid.top) / grid.pitch - 0.5 }
}

onMounted(() => {
  if (!props.lively || prefersReducedMotion()) return
  const area = canvas.value.parentElement
  useEventListener(area, 'pointermove', (event) => {
    if (event.pointerType === 'touch' || !grid) return
    const next = wellAt(event)
    // A hand moving through the liquid drags a wave along.
    if (pointer && layer?.liquid && next.y > grid.rows - liquidRows - 2) splash(next.x, Math.min(0.12, Math.abs(next.x - pointer.x) * 0.06))
    pointer = next
    wake()
  }, { passive: true })
  useEventListener(area, 'pointerleave', () => {
    pointer = null
    wake()
  })
  useEventListener(area, 'pointerdown', (event) => {
    if (!grid || event.target.closest('a, button')) return
    const at = wellAt(event)
    if (layer?.liquid) release(at.x, at.y)
    ripples.push({ ...at, start: performance.now() })
    wake()
  }, { passive: true })
})

useResizeObserver(canvas, () => {
  const first = !grid
  if (!measure()) return
  first ? open() : show()
})
useIntersectionObserver(canvas, ([entry]) => {
  visible = entry.isIntersecting
  wake()
})
watch(() => props.scene, (next, before) => change((next.order ?? 0) >= (before.order ?? 0)), { flush: 'post' })
watch(() => props.place, () => grid && show(), { flush: 'post' })
onBeforeUnmount(() => {
  cancelAnimationFrame(frame)
  timers.forEach(clearTimeout)
})
</script>

<template>
  <canvas ref="canvas" class="well-plate" aria-hidden="true" />
</template>

<style scoped>
.well-plate { position: absolute; inset: 0; z-index: -1; width: 100%; height: 100%; }
</style>
