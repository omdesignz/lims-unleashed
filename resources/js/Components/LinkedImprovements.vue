<script setup>
import { computed } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { ArrowUpRight, TrendingUp } from '@lucide/vue'
import { usePermission } from '@/Composables/usePermissions'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  items: { type: Array, default: () => [] },
  sourceType: { type: String, required: true }, sourceId: { type: Number, required: true },
  period: { type: String, default: null },
})
const page = usePage()
const { hasPermission } = usePermission()
const related = computed(() => props.items.filter(row => row.source_id === props.sourceId && row.period_start === props.period))
const canPropose = computed(() => !page.props.impersonation && hasPermission(['view_occurrences', 'manage_improvements'])
  && !related.value.some(row => row.open))
const connect = computed(() => route('improvements.index', {
  source_type: props.sourceType, source_id: props.sourceId, ...(props.period ? { period_start: props.period } : {}),
}))
</script>

<template>
  <section v-if="related.length || canPropose" :class="related.length ? 'pl-panel min-w-0' : 'min-w-0'" aria-label="Melhoria contínua">
    <div class="flex flex-wrap items-center justify-between gap-2" :class="{ 'pl-panel-head': related.length }">
      <h3 v-if="related.length" class="pl-k">Melhoria contínua</h3>
      <Link v-if="canPropose" :href="connect" class="ds-link inline-flex items-center gap-1 py-1 text-sm">
        <TrendingUp class="size-4 shrink-0" aria-hidden="true" />{{ related.length ? 'Nova melhoria' : 'Propor melhoria' }}
      </Link>
    </div>
    <ul v-if="related.length" class="divide-y divide-[var(--pl-line)]">
      <li v-for="row in related" :key="row.id" class="grid min-w-0 gap-1 p-4 text-sm">
        <Link :href="row.url" class="ds-link flex min-w-0 items-center gap-1">
          <span class="wrap-anywhere">{{ row.reference }} · {{ row.title }}</span><ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
        </Link>
        <p class="text-xs wrap-anywhere" :class="row.late ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
          {{ [row.label, row.total ? row.done + '/' + row.total + (row.total === 1 ? ' acção' : ' acções') : '', row.owner, row.deadline ? (row.late ? 'Em atraso · ' : 'Até ') + formatDate(row.deadline) : ''].filter(Boolean).join(' · ') }}
        </p>
      </li>
    </ul>
  </section>
</template>
