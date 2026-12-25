<script setup>
import { ref } from 'vue'
import { useIntersectionObserver } from '@vueuse/core'
import { FileSearch, ListChecks, RotateCcw, UserRoundCheck } from '@lucide/vue'

defineProps({ steps: { type: Array, required: true } })
const icons = [FileSearch, ListChecks, UserRoundCheck]
const scene = ref(null)
const started = ref(false)
const replay = ref(0)
const { stop } = useIntersectionObserver(scene, ([entry]) => {
  if (entry.isIntersecting) {
    started.value = true
    stop()
  }
}, { threshold: 0.3 })
</script>

<template>
  <div ref="scene" class="flow" :class="{ started }">
    <svg viewBox="0 0 540 390" fill="none" aria-hidden="true">
      <defs>
        <pattern id="grid" width="72" height="36" patternUnits="userSpaceOnUse">
          <path d="M0 0 72 36M72 0 0 36" stroke="#719fff" stroke-opacity=".16" />
          <circle cx="36" cy="18" r="1.5" fill="#80caff" opacity=".4"/>
        </pattern>
        <linearGradient id="glass" x2="0.8" y2="1">
          <stop stop-color="#98efff"/><stop offset="1" stop-color="#147aff"/>
        </linearGradient>
        <radialGradient id="light">
          <stop stop-color="#217bff" stop-opacity=".58"/><stop offset="1" stop-color="#217bff" stop-opacity="0"/>
        </radialGradient>
      </defs>
      <rect width="540" height="390" fill="url(#grid)" />
      <ellipse cx="153" cy="210" rx="200" ry="180" fill="url(#light)"/>
      <path d="m-20 305 172 86 378-189M16 150l136-68L340 176M151 0V390" stroke="#80caff" stroke-opacity=".5" stroke-dasharray="3 7"/>
      <g :key="replay">
        <g v-for="(step, i) in steps" :key="step" :transform="`translate(152 ${281 - i*96})`">
          <g class="layer" :style="{ '--delay': i * 780 + 'ms' }">
            <g stroke="#bceeff" stroke-linejoin="round" stroke-width="1.3">
              <path d="M-91 0 0 46 91 0V32L0 78 -91 32Z" fill="#0859d1"/>
              <path d="M0 46 91 0V32L0 78Z" fill="#113e98"/>
              <path d="m0-46 91 46L0 46 -91 0Z" fill="url(#glass)" />
              <path d="m-80 0 80 40 80-40 -80-40Z" stroke-opacity=".65"/>
              <path d="M-91 23 0 69 91 23" stroke="#6de5ff" stroke-width="3"/>
            </g>
            <circle v-for="n in 3" :key="n" :cx="-88+n*9" :cy="7+n*4.5" r="2" fill="#cffaff"/>
            <component :is="icons[i]" x="-23" y="-23" width="46" height="46" transform="scale(1 .65) rotate(-30)" color="#072e70" />
            <path d="m62 28 40-20h35" stroke="#99daff"/>
            <circle cx="62" cy="28" r="3" fill="#fff"/><circle cx="137" cy="8" r="3" fill="#83e9ff"/>
            <text x="155" y="0" fill="#95deff" font-size="12" font-family="var(--pl-mono)">0{{ i + 1 }} / {{ i === 2 ? 'EQUIPA' : 'AGENTE' }}</text>
            <text x="155" y="25" fill="white" font-size="19" font-weight="600">{{ step }}</text>
          </g>
        </g>
      </g>
    </svg>
    <button type="button" aria-label="Repetir animação" @click="replay++"><RotateCcw class="size-4" aria-hidden="true" /></button>
  </div>
</template>

<style scoped>
.flow { position: relative; }
svg { width: 100%; }
button { position: absolute; bottom: 0; right: 0; display: grid; place-items: center; width: 44px; height: 44px; border: 1px solid #ffffff50; border-radius: 50%; }
button:hover { background: #ffffff20; }
@media (prefers-reduced-motion: no-preference) {
  .started .layer { animation: illuminate 920ms var(--pl-ease) var(--delay) backwards; }
  @keyframes illuminate {
    0% { opacity: .24; transform: translateY(14px); }
    55% { opacity: 1; filter: drop-shadow(0 0 15px #48cfff); }
    100% { filter: drop-shadow(0 0 0 transparent); }
  }
}
@media (prefers-reduced-motion: reduce) { button { display: none; } }
</style>
