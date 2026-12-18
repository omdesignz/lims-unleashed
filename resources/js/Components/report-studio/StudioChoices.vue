<script setup>
import { ref, useId, watch } from 'vue'
import { useResizeObserver } from '@vueuse/core'
import { ChevronLeft, ChevronRight } from '@lucide/vue'

const props = defineProps({
  label: { type: String, required: true },
  count: { type: Number, required: true },
})

const id = useId()
const list = ref(null)
const first = ref(0)
const visible = ref(1)

function measure() {
  const row = list.value
  if (!row?.clientWidth) return
  const width = row.children[1]?.offsetLeft - row.children[0]?.offsetLeft
  visible.value = width ? Math.round(row.clientWidth / width) : 1
  first.value = width ? Math.round(row.scrollLeft / width) : 0
}

function step(direction) {
  const index = Math.max(0, Math.min(first.value + direction * visible.value, props.count - visible.value))
  const row = list.value
  row.scrollLeft = row.children[index].offsetLeft - row.firstElementChild.offsetLeft
  measure()
}

useResizeObserver(list, measure)
watch(() => props.count, measure, { flush: 'post' })
</script>

<template>
  <section class="studio-choices" :aria-label="label">
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-base font-bold text-[var(--ds-text)]">{{ label }}</h2>
      <div v-if="count > visible" class="flex items-center gap-1">
        <span class="mr-2 text-sm tabular-nums text-[var(--ds-text-muted)]" role="status">
          {{ first + 1 }}<template v-if="visible > 1">–{{ Math.min(first + visible, count) }}</template> de {{ count }}
        </span>
        <button type="button" class="ds-icon-button" aria-label="Anteriores" :aria-controls="id" :disabled="first === 0" @click="step(-1)">
          <ChevronLeft aria-hidden="true" />
        </button>
        <button type="button" class="ds-icon-button" aria-label="Seguintes" :aria-controls="id" :disabled="first + visible >= count" @click="step(1)">
          <ChevronRight aria-hidden="true" />
        </button>
      </div>
    </div>
    <ul :id="id" ref="list" :aria-label="label" @scroll.passive="measure"><slot /></ul>
  </section>
</template>

<style scoped>
.studio-choices {
  container-type: inline-size;
  min-width: 0;
}
ul {
  --columns: 1;
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: calc((100% - (var(--columns) - 1) * 1rem) / var(--columns));
  gap: 1rem;
  margin: -.25rem;
  padding: .25rem;
  overflow-x: auto;
  scroll-snap-type: inline mandatory;
  scroll-padding-inline: .25rem;
  scrollbar-width: thin;
}
:slotted(li) {
  min-width: 0;
  overflow-wrap: anywhere;
  scroll-snap-align: start;
}
:slotted(li) > * {
  height: 100%;
}
@container (min-width: 36rem) {
  ul { --columns: 2; }
}
@container (min-width: 54rem) {
  ul { --columns: 3; }
}
</style>
