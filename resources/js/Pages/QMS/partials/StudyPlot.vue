<script setup>
import { computed } from 'vue'
import { exact, studyPlot } from '@/Support/methodValidation.mjs'

const props = defineProps({ study: { type: Object, required: true }, result: { type: Object, required: true }, unit: String })
const plot = computed(() => studyPlot(props.study, props.result))
const axis = computed(() => plot.value.linear ? 'Nível' : plot.value.grouped ? 'Série' : 'Leitura')
const fit = computed(() => plot.value.linear ? 'Ajuste linear' : 'Média')
const scale = computed(() => plot.value.linear ? 'Resposta' : props.unit)
const pct = n => n + '%'
const title = point => axis.value + ' ' + exact(point.horizontal) + ' · ' + exact(point.vertical) + (plot.value.linear ? '' : ' ' + props.unit)
// Keep a dense series in a single SVG path, with a mark at every reading.
const dense = computed(() => plot.value?.points.length > 300
  ? plot.value.points.map(p => 'M' + p.x.toFixed(3) + ',' + p.y.toFixed(3) + 'h.001').join('') : '')
</script>

<template>
  <figure v-if="plot" class="min-w-0 text-xs text-[var(--pl-muted)]">
    <figcaption class="mb-2 flex flex-wrap items-center gap-x-3 gap-y-1">
      <span class="pt-key pt-fit">{{ fit }}</span>
      <span v-if="plot.reference != null" class="pt-key pt-ref">Referência</span>
      <span v-if="plot.grouped" class="pt-key pt-group">Média da série</span>
      <span v-if="scale" class="ml-auto min-w-0 wrap-anywhere">{{ scale }}</span>
    </figcaption>
    <div class="pt" role="img" :aria-label="[axis, exact(plot.first), 'a', exact(plot.last), '·', exact(plot.low), 'a', exact(plot.high), scale].join(' ')">
      <div class="pt-labels pl-num">
        <span :style="{ top: plot.flat ? '50%' : '9%' }">{{ exact(plot.high) }}</span>
        <span v-if="!plot.flat" style="top: 91%">{{ exact(plot.low) }}</span>
      </div>
      <div class="pt-area">
        <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
          <path v-if="!plot.flat" d="M0,9 H100 M0,91 H100" class="pt-guide" />
          <line x1="4" x2="96" :y1="plot.start" :y2="plot.end" />
          <line v-if="plot.reference !== null" class="pt-ref" x1="0" x2="100" :y1="plot.reference" :y2="plot.reference" />
          <path v-if="dense" :d="dense" class="pt-dense" />
        </svg>
        <template v-if="!dense">
          <i v-for="(point, index) in plot.points" :key="index" :style="{ left: pct(point.x), top: pct(point.y) }" :title="title(point)" />
        </template>
        <b v-for="(point, index) in plot.means" :key="index" :style="{ left: pct(point.x), top: pct(point.y) }" />
      </div>
      <div class="col-start-2 flex min-w-0 justify-between gap-2 pt-1">
        <span class="pl-num">{{ exact(plot.first) }}</span><span>{{ axis }}{{ plot.linear && unit ? ' (' + unit + ')' : '' }}</span><span class="pl-num">{{ exact(plot.last) }}</span>
      </div>
    </div>
  </figure>
</template>

<style scoped>
.pt { display: grid; grid-template-columns: fit-content(34%) minmax(0, 1fr); column-gap: 8px; overflow-wrap: anywhere; }
.pt-labels { position: relative; display: grid; justify-items: end; }
.pt-labels span { position: relative; height: min-content; grid-area: 1 / 1; text-align: right; translate: 0 -50%; }
.pt-area { position: relative; height: 118px; border-bottom: 1px solid var(--pl-line-strong); border-left: 1px solid var(--pl-line-strong); }
.pt-area svg { position: absolute; inset: 0; width: 100%; height: 100%; }
.pt line, .pt path { fill: none; stroke: var(--pl-fg); stroke-width: 1; vector-effect: non-scaling-stroke; }
.pt .pt-guide { stroke: var(--pl-line); }
.pt .pt-ref { stroke: var(--pl-accent-text); stroke-dasharray: 5 4; stroke-width: 2; }
.pt .pt-dense { stroke: var(--pl-accent); stroke-width: 4; stroke-linecap: round; }
.pt i, .pt b { position: absolute; translate: -50% -50%; }
.pt i { width: 8px; height: 8px; border: 1px solid var(--pl-bg); background: var(--pl-accent); }
.pt b { width: 16px; height: 3px; background: var(--pl-fg); }
.pt-key { display: inline-flex; gap: 5px; align-items: center; }
.pt-key::before { content: ''; width: 16px; border-top: 1px solid var(--pl-fg); }
.pt-key.pt-ref::before { border-top: 2px dashed var(--pl-accent-text); }
.pt-group::before { border-width: 3px; }
</style>
