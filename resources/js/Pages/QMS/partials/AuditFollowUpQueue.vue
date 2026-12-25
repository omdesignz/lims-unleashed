<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { ArrowRight, ChevronLeft, ChevronRight, Search } from '@lucide/vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { answers, findingTone } from '@/Support/audits.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  rows: { type: Array, required: true },
  state: { type: Object, required: true },
  year: { type: Number, required: true },
})
const search = ref(props.state.q)
const loading = ref(false)
const cells = computed(() => [
  ['all', 'Por concluir'], ['mine', 'A meu cargo'], ['late', 'Em atraso', 'bad'],
  ['link', 'Por ligar'], ['actions', 'Em tratamento'], ['review', 'Por rever'],
].map(([key, label, tone]) => ({ key, label, tone, value: props.state.counts[key] })))
function go(queue, page = 1) {
  if (loading.value) return
  loading.value = true
  router.get(route('internal-audits.index'), { queue, page, q: search.value.trim() || undefined, year: props.year }, {
    preserveState: true, preserveScroll: page === 1 && props.state.page === 1,
    only: ['findings', 'followUp', 'counts'], onFinish: () => { loading.value = false },
  })
}
function clear() {
  search.value = ''
  go('all')
}
</script>

<template>
  <section class="grid min-w-0 gap-4" aria-label="Seguimento de todos os anos" :aria-busy="loading">
    <StateCells :items="cells" :model-value="state.queue" label="Filtrar constatações de todos os anos" @update:model-value="go($event)" />
    <div class="flex flex-wrap items-center justify-between gap-3">
      <form class="flex w-full max-w-xl items-center gap-2" role="search" @submit.prevent="go(state.queue)">
        <BaseInput v-model="search" type="search" class="min-w-0 flex-1" aria-label="Pesquisar constatações" placeholder="Referência, pessoa ou NC" maxlength="150" />
        <button type="submit" class="ds-button ds-button-secondary" :disabled="loading"><Search aria-hidden="true" /> Procurar</button>
      </form>
      <button v-if="state.counts.unassigned || state.queue === 'unassigned'" type="button" class="ds-button ds-button-secondary" :aria-pressed="state.queue === 'unassigned'" @click="go(state.queue === 'unassigned' ? 'all' : 'unassigned')">
        Sem responsável · {{ state.counts.unassigned }}
      </button>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
      <p class="text-[var(--pl-muted)]" role="status">{{ loading ? 'A consultar…' : counted(state.total, 'constatação', 'constatações') + ' por acompanhar' }}</p>
      <Link v-if="state.canViewCases" class="ds-link" :href="route('vap_non_conformities.index', { scope: 'audit', tasks: 'all' })">Acções correctivas de auditorias</Link>
    </div>
    <ul v-if="rows.length" class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
      <li v-for="row in rows" :key="row.id" class="grid min-w-0 gap-3 py-4 text-sm lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,0.65fr)] lg:items-center lg:gap-6">
        <div class="grid min-w-0 gap-1">
          <Link class="ds-link flex items-center gap-1 wrap-anywhere" :href="route('internal-audits.show', { audit: row.audit.id, finding: row.id })">
            {{ row.reference }} · {{ row.audit.title }} <ArrowRight class="size-4 shrink-0" aria-hidden="true" />
          </Link>
          <p class="line-clamp-2 wrap-anywhere">{{ row.evidence || row.question }}</p>
          <p class="text-xs text-[var(--pl-muted)]">{{ answers[row.verdict].label }}{{ row.clause ? ' · Cl. ' + row.clause : '' }}</p>
        </div>
        <div class="grid min-w-0 justify-items-start gap-1.5">
          <StatusChip :tone="findingTone(row.follow_up)">{{ row.follow_up.label }}</StatusChip>
          <div v-if="row.non_conformity" class="flex flex-wrap items-center gap-2 text-xs">
            <Link :href="route('vap_non_conformities.show', row.non_conformity.id)" class="ds-link pl-num wrap-anywhere">{{ row.non_conformity.nc_number }}</Link>
            <span v-if="row.non_conformity.total">Eficácia · {{ row.non_conformity.effective }}/{{ row.non_conformity.total }}</span>
          </div>
        </div>
        <div class="grid gap-1 wrap-anywhere">
          <Link v-if="row.follow_up.next_action_id && row.non_conformity" class="ds-link" :href="route('vap_non_conformities.show', { nonConformity: row.non_conformity.id, action: row.follow_up.next_action_id })">{{ row.follow_up.next_label }}</Link>
          <span v-else>{{ row.follow_up.next_label || 'Revisão da auditoria' }}</span>
          <span class="text-xs" :class="row.follow_up.late ? 'font-semibold text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
            {{ row.follow_up.late ? 'Em atraso · ' : '' }}{{ row.follow_up.next_due ? formatDate(row.follow_up.next_due) : 'Sem prazo' }} · {{ row.follow_up.next_owner || (!row.follow_up.next_due ? row.follow_up.owner : null) || 'Por atribuir' }}
          </span>
          <span v-if="row.follow_up.next_label && row.follow_up.next_label !== 'Revisão da auditoria'" class="text-xs text-[var(--pl-muted)]">Seguimento · {{ row.follow_up.owner || 'Por atribuir' }}</span>
        </div>
      </li>
    </ul>
    <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6">
      <strong>{{ state.counts.all ? 'Sem resultados para estes filtros.' : 'Nenhuma constatação pendente.' }}</strong>
      <button v-if="state.counts.all" type="button" class="ds-link" @click="clear">Ver todas as pendências</button>
    </div>
    <div v-if="state.pages > 1" class="flex items-center justify-end gap-3 text-sm">
      <button type="button" class="ds-icon-button" :disabled="loading || state.page === 1" aria-label="Página anterior" @click="go(state.queue, state.page - 1)"><ChevronLeft aria-hidden="true" /></button>
      <span>{{ state.page }} de {{ state.pages }}</span>
      <button type="button" class="ds-icon-button" :disabled="loading || state.page >= state.pages" aria-label="Página seguinte" @click="go(state.queue, state.page + 1)"><ChevronRight aria-hidden="true" /></button>
    </div>
  </section>
</template>
