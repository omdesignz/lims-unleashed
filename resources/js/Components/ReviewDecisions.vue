<script setup>
import { computed } from 'vue'
import { usePermission } from '@/Composables/usePermissions'
import { Link, usePage } from '@inertiajs/vue3'
import { ArrowRight, CalendarPlus } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  decisions: { type: Array, default: () => [] },
  sourceType: { type: String, default: null }, sourceId: { type: Number, default: null },
})
const page = usePage()
const { hasPermission } = usePermission()
const prepare = computed(() => props.sourceType && props.sourceId && !page.props.impersonation
  && hasPermission('view_occurrences') && hasPermission('edit_occurrences')
  ? route('management-reviews.prepare', { source_type: props.sourceType, source_id: props.sourceId }) : null)
</script>

<template>
  <section v-if="decisions.length || prepare" :class="decisions.length ? 'pl-panel min-w-0' : 'min-w-0'" aria-label="Decisões da gestão">
    <div class="flex flex-wrap items-center justify-between gap-2" :class="{ 'pl-panel-head': decisions.length }">
      <h2 v-if="decisions.length" class="pl-k">Decisões da gestão</h2>
      <Link v-if="prepare" :href="prepare" class="ds-link inline-flex items-center gap-1 py-1 text-sm"><CalendarPlus aria-hidden="true" class="size-4" /> Levar à revisão pela gestão</Link>
    </div>
    <ul v-if="decisions.length" class="divide-y divide-[var(--pl-line)]">
      <li v-for="item in decisions" :key="item.id" class="grid min-w-0 gap-1 p-4 text-sm">
        <Link :href="item.url" class="ds-link flex items-center gap-1 text-xs">{{ item.review }} · {{ item.reference }} <ArrowRight class="size-4" aria-hidden="true" /></Link>
        <p class="line-clamp-3 wrap-anywhere">{{ item.decision }}</p>
        <p v-if="sourceType === 'rating' && item.outdated" class="text-xs text-[var(--pl-bad)]">O seguimento mudou. Reveja a eficácia da decisão.</p>
        <p v-else-if="sourceType === 'rating' && item.blocked && item.pending" class="pl-muted text-xs">Aguarda o seguimento da avaliação e da reclamação associada.</p>
        <p v-else-if="sourceType === 'complaint' && item.outdated" class="text-xs text-[var(--pl-bad)]">A reclamação ou o trabalho associado mudou. Reveja a eficácia da decisão.</p>
        <p v-else-if="sourceType === 'complaint' && item.blocked && item.pending" class="pl-muted text-xs">A verificação da decisão aguarda o encerramento da reclamação.</p>
        <p v-else-if="sourceType === 'quality_objective' && item.outdated" class="text-xs text-[var(--pl-bad)]">O objectivo mudou. Reveja a eficácia da decisão.</p>
        <p v-else-if="sourceType === 'quality_objective' && item.blocked && item.pending" class="text-xs text-[var(--pl-muted)]">A verificação da decisão aguarda o seguimento deste objectivo.</p>
        <p class="text-xs" :class="item.late ? 'font-semibold text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
          {{ item.label }} · {{ item.owner || 'Por atribuir' }}<template v-if="item.deadline"> · {{ item.late ? 'Em atraso' : 'Até' }} {{ formatDate(item.deadline) }}</template>
        </p>
      </li>
    </ul>
  </section>
</template>
