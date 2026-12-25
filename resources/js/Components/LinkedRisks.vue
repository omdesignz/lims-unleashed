<script setup>
import { computed } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { ArrowUpRight, Grid2X2 } from '@lucide/vue'
import { usePermission } from '@/Composables/usePermissions'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  items: { type: Array, default: () => [] },
  sourceType: { type: String, required: true }, sourceId: { type: Number, default: null },
  label: { type: String, default: 'Associar risco ou oportunidade' },
})
const page = usePage()
const { hasPermission } = usePermission()
const connect = computed(() => props.sourceId && !page.props.impersonation && hasPermission('manage_risks')
  ? route('risks.index', { source_type: props.sourceType, source_id: props.sourceId }) : null)
</script>

<template>
  <section v-if="items.length || connect" :class="items.length ? 'pl-panel min-w-0' : 'min-w-0'" aria-label="Riscos e oportunidades associados">
    <div class="flex flex-wrap items-center justify-between gap-2" :class="{ 'pl-panel-head': items.length }">
      <h3 v-if="items.length" class="pl-k">Riscos e oportunidades</h3>
      <Link v-if="connect" :href="connect" class="ds-link inline-flex items-center gap-1 py-1 text-sm"><Grid2X2 aria-hidden="true" class="size-4 shrink-0" />{{ label }}</Link>
    </div>
    <ul v-if="items.length" class="divide-y divide-[var(--pl-line)]">
      <li v-for="row in items" :key="row.id" class="grid min-w-0 gap-1 p-4 text-sm">
        <Link :href="row.url" class="ds-link flex min-w-0 items-center gap-1"><span class="wrap-anywhere">{{ row.reference }} · {{ row.title }}</span><ArrowUpRight aria-hidden="true" class="size-4 shrink-0" /></Link>
        <p class="text-xs wrap-anywhere" :class="row.late ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
          {{ [row.label, row.score ? row.score + '/25' : '', row.owner, row.deadline ? (row.late ? 'Em atraso · ' : 'Até ') + formatDate(row.deadline) : ''].filter(Boolean).join(' · ') }}
        </p>
      </li>
    </ul>
  </section>
</template>
