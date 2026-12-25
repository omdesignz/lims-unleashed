<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { ArrowRight, ChevronLeft, ChevronRight, Search } from '@lucide/vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { decisionTones } from '@/Support/managementReviews.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  state: { type: Object, required: true },
})
const search = ref(props.state.q)
const loading = ref(false)
const cells = computed(() => [
  ['all', 'Em aberto'], ['mine', 'A meu cargo'], ['late', 'Em atraso', 'bad'],
  ['review', 'A verificar'], ['rework', 'Sem eficácia'], ['blocked', 'A aguardar origem'],
  ...(props.state.counts.unassigned || props.state.queue === 'unassigned' ? [['unassigned', 'Reatribuir', 'bad']] : []),
].map(([key, label, tone]) => ({ key, label, tone, value: props.state.counts[key] })))
function go(queue, page = 1) {
  if (loading.value) return
  loading.value = true
  router.get(route('management-reviews.index'), { queue, page, q: search.value.trim() || undefined }, {
    preserveState: true, preserveScroll: page === 1 && props.state.page === 1,
    only: ['followUp', 'filters'], onFinish: () => { loading.value = false },
  })
}
function clear() {
  search.value = ''
  go('all')
}
</script>

<template>
  <section class="grid min-w-0 gap-4" aria-label="Seguimento de todos os anos" :aria-busy="loading">
    <StateCells :items="cells" :model-value="state.queue" label="Filtrar decisões de todos os anos" @update:model-value="go($event)" />
    <div class="flex flex-wrap items-center justify-between gap-3">
      <form class="flex w-full max-w-xl items-center gap-2" role="search" @submit.prevent="go(state.queue)">
        <BaseInput v-model="search" type="search" class="min-w-0 flex-1" aria-label="Pesquisar decisões" placeholder="Decisão, origem ou pessoa" maxlength="150" />
        <button type="submit" class="ds-button ds-button-secondary" :disabled="loading"><Search aria-hidden="true" /> Procurar</button>
      </form>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
      <p class="text-[var(--pl-muted)]" role="status">{{ loading ? 'A consultar…' : counted(state.total, 'decisão', 'decisões') + ' por acompanhar' }}</p>
    </div>
    <ul v-if="state.items.length" class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
      <li v-for="row in state.items" :key="row.id" class="grid min-w-0 gap-3 py-4 text-sm lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,0.65fr)] lg:items-center lg:gap-6">
        <div class="grid min-w-0 gap-1">
          <span class="pl-num text-xs text-[var(--pl-muted)]">{{ row.review.reference }} · {{ row.reference }}</span>
          <Link class="ds-link flex items-center gap-1 wrap-anywhere" :href="row.url">
            <span class="line-clamp-3">{{ row.decision }}</span> <ArrowRight class="size-4 shrink-0" aria-hidden="true" />
          </Link>
          <Link v-if="row.source" :href="row.source.url" class="ds-link justify-self-start text-xs wrap-anywhere">{{ row.source.reference }} · {{ row.source.state }}</Link>
        </div>
        <div class="grid min-w-0 justify-items-start gap-1.5">
          <StatusChip :tone="decisionTones[row.state]">{{ row.label }}</StatusChip>
          <span v-if="row.outdated || row.blocked" class="text-xs text-[var(--pl-muted)]">{{ row.outdated ? 'A origem mudou após a verificação' : 'Aguarda conclusão na origem' }}</span>
        </div>
        <div class="grid gap-1 wrap-anywhere">
          <span v-if="row.needs_owner" class="text-xs font-semibold text-[var(--pl-bad)]">Reatribuir</span>
          <strong>{{ row.owner || 'Por atribuir' }}</strong>
          <span class="text-xs" :class="row.late ? 'font-semibold text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
            {{ row.late ? 'Em atraso · ' : '' }}{{ row.state === 'implemented' ? 'Verificar' : 'Executar' }} até {{ formatDate(row.deadline) }}
          </span>
        </div>
      </li>
    </ul>
    <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6">
      <strong>{{ state.counts.all ? 'Sem resultados para estes filtros.' : 'Nenhuma decisão pendente.' }}</strong>
      <p v-if="!state.counts.all" class="text-sm text-[var(--pl-muted)]">As propostas aparecem aqui quando a acta é aprovada.</p>
      <button v-if="state.counts.all" type="button" class="ds-link" @click="clear">Ver todas as pendências</button>
    </div>
    <div v-if="state.pages > 1" class="flex items-center justify-end gap-3 text-sm">
      <button type="button" class="ds-icon-button" :disabled="loading || state.page === 1" aria-label="Página anterior" @click="go(state.queue, state.page - 1)"><ChevronLeft aria-hidden="true" /></button>
      <span>{{ state.page }} de {{ state.pages }}</span>
      <button type="button" class="ds-icon-button" :disabled="loading || state.page >= state.pages" aria-label="Página seguinte" @click="go(state.queue, state.page + 1)"><ChevronRight aria-hidden="true" /></button>
    </div>
  </section>
</template>
