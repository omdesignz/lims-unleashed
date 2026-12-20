<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import Sparkline from '@/Components/plano/Sparkline.vue'
import { isNumeric, reportValue } from '@/Support/reports.mjs'
import { counted } from '@/Utils/presentation.mjs'

/** One table of a report: the first rows at once, the others when asked for. */
const props = defineProps({ table: { type: Object, required: true } })
const FIRST = 10
const open = ref(false)
const rows = computed(() => (open.value ? props.table.rows : props.table.rows.slice(0, FIRST)))
const hidden = computed(() => props.table.total - props.table.rows.length)
</script>

<template>
  <section class="pl-panel" :aria-label="table.title">
    <div class="pl-panel-head"><h2 class="pl-k">{{ table.title }}</h2><span class="pl-num text-xs text-[var(--pl-muted)]">{{ counted(table.total, 'linha', 'linhas') }}</span></div>
    <DataTable>
      <thead><tr><th v-for="column in table.columns" :key="column.key" scope="col" :class="{ 'text-right': isNumeric(column.format) }">{{ column.label }}</th></tr></thead>
      <tbody>
        <tr v-for="(row, index) in rows" :key="index">
          <td v-for="(column, position) in table.columns" :key="column.key" :class="{ 'pl-num text-right': isNumeric(column.format), 'pl-num': column.format === 'date' }">
            <Link v-if="position === 0 && row.url" :href="row.url" class="ds-link">{{ reportValue(row[column.key], column.format) }}</Link>
            <span v-else-if="column.format === 'trend' && row[column.key]?.length" class="relative block h-11 w-28 max-md:ml-auto"><Sparkline :values="row[column.key]" :label="reportValue(row[column.key], 'trend')" /></span>
            <template v-else>{{ reportValue(row[column.key], column.format) }}</template>
          </td>
        </tr>
      </tbody>
    </DataTable>
    <p v-if="table.note || hidden > 0" class="border-t border-[var(--pl-line)] px-4 py-3 text-xs text-[var(--pl-muted)]">{{ [table.note, hidden > 0 && `Mostra ${table.rows.length} de ${table.total}. Encurte o período para ver os outros.`].filter(Boolean).join(' ') }}</p>
    <button v-if="table.rows.length > FIRST" type="button" class="pl-row w-full border-t border-[var(--pl-line)] text-left" :aria-expanded="open" @click="open = !open">{{ open ? 'Mostrar menos' : `Mostrar as ${table.rows.length} linhas` }}</button>
  </section>
</template>
