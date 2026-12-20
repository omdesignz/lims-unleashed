<script setup>
import { computed } from 'vue'
import { compareClauses, serious } from '@/Support/responsibilities.mjs'

/**
 * The clauses of ISO/IEC 17025 that ask for someone, side by side: a full cell is answered
 * for, an outlined one has nobody yet, an empty one is missing from the matrix.
 */
const props = defineProps({
  entries: { type: Array, required: true },
  missing: { type: Array, required: true },
  size: { type: Number, required: true },
  selected: { type: String, default: null },
  canManage: Boolean,
})
defineEmits(['pick'])

const cells = computed(() => {
  const present = new Map()
  for (const entry of props.entries.filter(item => item.clause && ['live', 'scheduled'].includes(item.state))) {
    const cell = present.get(entry.clause) ?? { clause: entry.clause, titles: [], state: 'held' }
    cell.titles.push(entry.activity)
    if (entry.issues.some(issue => serious.includes(issue))) cell.state = 'open'
    present.set(entry.clause, cell)
  }
  return [...present.values(), ...props.missing.map(item => ({ clause: item.clause, titles: [item.activity], state: 'missing' }))].sort((a, b) => compareClauses(a.clause, b.clause))
})
const held = computed(() => props.size - props.missing.length - cells.value.filter(cell => cell.state === 'open' && Number(cell.clause.split('.')[0]) >= 4).length)
const words = { held: 'com responsável e aprovador', open: 'por resolver', missing: 'em falta na matriz' }
</script>

<template>
  <section class="cs" aria-labelledby="clauses-title">
    <header>
      <h2 id="clauses-title" class="text-sm"><strong>{{ Math.max(0, held) }} de {{ size }}</strong> cláusulas da ISO/IEC 17025 com quem responda</h2>
      <slot />
    </header>
    <ol>
      <li v-for="cell in cells" :key="cell.clause">
        <button type="button" :data-state="cell.state" :aria-pressed="selected === cell.clause" :disabled="cell.state === 'missing' && !canManage" :title="`${cell.clause} ${cell.titles.join('; ')} (${words[cell.state]})`" :aria-label="`${cell.clause}, ${cell.titles.join('; ')}, ${words[cell.state]}`" @click="$emit('pick', cell.clause)">{{ cell.clause }}</button>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.cs { display: grid; gap: 14px; border-block: 1px solid var(--pl-line); padding: 16px 0; }
.cs > header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
ol { display: grid; grid-template-columns: repeat(auto-fit, minmax(42px, 1fr)); gap: 4px; }
button { width: 100%; min-height: 36px; border: 1px solid transparent; font: 500 var(--type-caption)/1 var(--pl-mono); }
button[data-state="held"] { background: var(--pl-accent); color: var(--pl-accent-ink); }
button[data-state="open"] { border-color: var(--pl-accent); color: var(--pl-accent-text); }
button[data-state="missing"] { border: 1px dashed var(--pl-line-strong); color: var(--pl-faint); }
button[data-state="missing"]:not(:disabled):hover { border-color: var(--pl-fg); color: var(--pl-fg); }
button[aria-pressed="true"] { outline: 2px solid var(--pl-fg); outline-offset: 2px; }
@media (pointer: coarse) { button { min-height: 44px; } }
</style>
