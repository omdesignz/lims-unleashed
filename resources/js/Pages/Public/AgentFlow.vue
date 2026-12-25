<script setup>
import { ref } from 'vue'
import { useIntersectionObserver } from '@vueuse/core'
import { Check, RotateCcw, TriangleAlert, UserRound } from '@lucide/vue'

defineProps({
  steps: { type: Array, required: true },
  rows: { type: Array, required: true },
})
const scene = ref(null)
const started = ref(false)
const replay = ref(0)
const { stop } = useIntersectionObserver(scene, ([entry]) => {
  if (entry.isIntersecting) {
    started.value = true
    stop()
  }
}, { threshold: 0.35 })
</script>

<template>
  <figure ref="scene" class="flow" :class="{ started }">
    <figcaption>
      Exemplo ilustrativo
      <button type="button" aria-label="Repetir animação" @click="replay++"><RotateCcw aria-hidden="true" /></button>
    </figcaption>
    <div :key="replay">
      <ul>
        <li v-for="(row, index) in rows" :key="row.name" :class="{ flagged: row.flag }" :style="{ '--turn': index }">
          <span>{{ row.name }}</span>
          <strong>{{ row.value }}</strong>
          <span class="note">{{ row.note }}</span>
          <em v-if="row.flag"><TriangleAlert aria-hidden="true" />{{ row.flag }}</em>
        </li>
      </ul>
      <ol>
        <li v-for="(step, index) in steps" :key="step" :class="{ team: index === steps.length - 1 }" :style="{ '--turn': rows.length + index }">
          <component :is="index === steps.length - 1 ? UserRound : Check" aria-hidden="true" />
          <span>{{ index === steps.length - 1 ? 'Equipa' : 'Agente' }}</span>
          <strong>{{ step }}</strong>
        </li>
      </ol>
    </div>
  </figure>
</template>

<style scoped>
.flow { background: var(--paper); color: var(--ink); min-width: 0; }
figcaption { display: flex; align-items: center; justify-content: space-between; padding-left: 28px; font-size: .9rem; border-bottom: 1px solid color-mix(in srgb, var(--ink) 16%, var(--paper)); }
button { display: grid; place-items: center; width: 52px; height: 52px; cursor: pointer; transition: background .2s, color .2s; }
button:hover { background: var(--ink); color: var(--paper); }
button svg { width: 18px; }
ul li { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr) minmax(0, 1fr); align-items: baseline; gap: 4px 16px; padding: 17px 28px; font-size: 1.02rem; border-bottom: 1px solid color-mix(in srgb, var(--ink) 10%, var(--paper)); }
ul strong { font-weight: 650; font-variant-numeric: tabular-nums; }
.note { text-align: right; font-size: .92rem; color: color-mix(in srgb, var(--ink) 72%, var(--paper)); }
.flagged { background: color-mix(in srgb, var(--critical) 9%, var(--paper)); }
.flagged strong, em { color: var(--critical); }
em { grid-column: 1 / -1; display: flex; align-items: center; gap: 8px; font-style: normal; font-weight: 600; font-size: .95rem; }
em svg { width: 17px; flex: none; }
ol { padding-top: 14px; }
ol li { display: grid; grid-template-columns: 20px 4.6rem minmax(0, 1fr); align-items: center; gap: 12px; padding: 7px 28px; }
ol svg { width: 19px; color: var(--success); }
ol strong { font-weight: 600; }
.team { margin-top: 14px; padding-block: 22px; background: var(--action); color: var(--paper); font-size: 1.15rem; }
.team svg { color: inherit; }
@media (width < 40rem) {
  ul li, ol li { padding-inline: 18px; }
  ul li { grid-template-columns: minmax(0, 1fr) auto; }
  .note { grid-column: 1 / -1; text-align: left; }
  figcaption { padding-left: 18px; }
  .team { font-size: 1rem; }
}
@media (prefers-reduced-motion: no-preference) {
  .flow:not(.started) :is(em, ol li) { opacity: 0; }
  .started ul li { animation: read .5s calc(var(--turn) * 210ms) backwards; }
  .started .flagged { animation: flag .5s calc(var(--turn) * 210ms) backwards; }
  .started em { animation: arrive .3s calc(var(--turn) * 210ms + 260ms) backwards; }
  .started ol li { animation: arrive .35s calc(var(--turn) * 210ms + 180ms) var(--pl-ease) backwards; }
  @keyframes read { 40% { background: color-mix(in srgb, var(--action) 20%, var(--paper)); } }
  @keyframes flag { from { background: var(--paper); } 40% { background: color-mix(in srgb, var(--action) 20%, var(--paper)); } }
  @keyframes arrive { from { opacity: 0; } }
}
@media (prefers-reduced-motion: reduce) { button { visibility: hidden; } }
</style>
