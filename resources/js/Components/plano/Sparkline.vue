<script setup>
import { computed } from 'vue'

/**
 * A trend small enough to sit in a tile or a table row: one line, the band it must
 * stay in, and a mark on every value outside it. The numbers are always written
 * next to it, so it only needs a name for screen readers.
 */
const props = defineProps({
  values: { type: Array, required: true },
  min: { type: [Number, String, null], default: null },
  max: { type: [Number, String, null], default: null },
  label: { type: String, required: true },
})

const number = value => (value === null || value === undefined || value === '' ? null : Number(value))
const low = computed(() => number(props.min))
const high = computed(() => number(props.max))
const readings = computed(() => props.values.map(number))

const domain = computed(() => {
  const known = [...readings.value, low.value, high.value].filter(value => value !== null)
  const bottom = Math.min(...known)
  const top = Math.max(...known)
  const padding = (top - bottom || Math.abs(top) || 1) * 0.12
  return [bottom - padding, top + padding]
})

const x = index => (readings.value.length < 2 ? 100 : (index / (readings.value.length - 1)) * 100)
const y = value => ((domain.value[1] - value) / (domain.value[1] - domain.value[0])) * 100

// A missing reading breaks the line instead of being drawn as a value.
const path = computed(() => readings.value.map((value, index) => (value === null
  ? ''
  : `${index && readings.value[index - 1] !== null ? 'L' : 'M'}${x(index).toFixed(2)} ${y(value).toFixed(2)}`)).join(''))

const outside = value => (low.value !== null && value < low.value) || (high.value !== null && value > high.value)
const marks = computed(() => readings.value
  .map((value, index) => ({ value, index }))
  .filter(({ value, index }) => value !== null && (outside(value) || index === readings.value.length - 1))
  .map(({ value, index }) => ({ index, left: `${x(index)}%`, top: `${y(value)}%`, bad: outside(value) })))

const band = computed(() => {
  if (low.value === null && high.value === null) return null
  const top = high.value === null ? 0 : y(high.value)
  return { y: top, height: (low.value === null ? 100 : y(low.value)) - top }
})

const hasLine = computed(() => readings.value.some(value => value !== null))
</script>

<template>
  <span class="pl-spark" role="img" :aria-label="label">
    <template v-if="hasLine">
      <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
        <rect v-if="band" class="pl-spark-band" x="0" width="100" :y="band.y" :height="band.height" />
        <path :d="path" vector-effect="non-scaling-stroke" />
      </svg>
      <i v-for="mark in marks" :key="mark.index" :data-bad="mark.bad || undefined" :style="{ left: mark.left, top: mark.top }" aria-hidden="true" />
    </template>
  </span>
</template>
