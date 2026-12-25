<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowRight, BookOpenCheck, CalendarClock, ClipboardCheck, FileBadge, ListChecks, UserRound } from '@lucide/vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { attention, trainingFilters, trainingTone, visiblePlans } from '@/Support/competence.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ plans: { type: Array, required: true }, personal: Boolean })
const filter = ref(null)
const term = ref('')
const cells = computed(() => [
  ['mine', 'A meu cargo', UserRound], ['pending', 'Em curso', ListChecks], ['assessment', 'Por avaliar', ClipboardCheck],
  ['approval', 'Por autorizar', FileBadge], ['documents', 'Revisão alterada', BookOpenCheck], ['late', 'Em atraso', CalendarClock],
].map(([key, label, icon]) => ({ key, label, icon, tone: key === 'late' ? 'bad' : 'neutral', value: props.plans.filter(trainingFilters[key]).length })))
const rows = computed(() => visiblePlans(props.plans, filter.value, term.value))
</script>

<template>
  <div class="grid min-w-0 gap-5">
    <StateCells :items="cells" label="Acompanhar a formação" :model-value="filter" @update:model-value="filter = filter === $event ? null : $event" />
    <div v-if="plans.length" class="flex flex-wrap items-end gap-3">
      <div class="min-w-0 grow sm:max-w-sm"><BaseInput v-model="term" label="Procurar" type="search" placeholder="Pessoa, competência ou referência" /></div>
      <BaseSelect v-model="filter" label="Mostrar" class="w-full sm:w-52">
        <option :value="null">Todos os planos</option>
        <option v-for="cell in cells" :key="cell.key" :value="cell.key">{{ cell.label }}</option>
        <option value="valid">Autorização válida</option><option value="history">Decisões e histórico</option>
      </BaseSelect>
      <span class="pl-muted pb-2 text-sm sm:ml-auto" role="status">{{ counted(rows.length, 'plano', 'planos') }}</span>
    </div>
    <div v-if="rows.length" class="min-w-0 overflow-auto">
      <DataTable>
        <thead><tr><th>Actividade e âmbito</th><th>Pessoa</th><th>Situação</th><th>A cargo de</th><th>Data</th><th><span class="sr-only">Abrir</span></th></tr></thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td><Link class="ds-link font-semibold wrap-anywhere" :href="row.url">{{ row.capability }}</Link>
              <small class="block pl-muted">{{ row.reference }} · {{ row.department || 'Todo o laboratório' }}</small></td>
            <td>{{ row.name }}<small v-if="row.priority === 'high' && row.open" class="block pl-muted">Prioridade alta</small></td>
            <td><StatusChip :tone="trainingTone(row)">{{ row.stage }}</StatusChip>
              <small v-if="attention(row) && row.stage !== 'Caducada'" class="mt-1 block pl-muted">{{ attention(row) }}</small></td>
            <td>{{ row.owner || '—' }}<small v-if="row.open && row.cycle > 1" class="block pl-muted">Ciclo {{ row.cycle }}</small></td>
            <td :class="{ 'text-[var(--pl-bad)]': row.late }"><span class="pl-num">{{ row.deadline ? formatDate(row.deadline) : '—' }}</span>
              <small v-if="row.deadline" class="block">{{ row.late ? 'Em atraso' : row.status === 'planned' ? 'Formação' : row.open ? 'Conclusão' : 'Validade' }}</small></td>
            <td><Link class="ds-table-action" :href="row.url" :aria-label="'Abrir ' + row.reference + ' · ' + row.name"><ArrowRight aria-hidden="true" /></Link></td>
          </tr>
        </tbody>
      </DataTable>
    </div>
    <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6">
      <p class="font-semibold">{{ plans.length ? 'Nenhum plano com estes filtros.' : personal ? 'Não há formação atribuída.' : 'Ainda não há planos de formação.' }}</p>
      <button v-if="plans.length" type="button" class="ds-link" @click="filter = null; term = ''">Limpar filtros</button>
      <p v-else class="text-sm pl-muted">{{ personal ? 'Aparecerão aqui as suas formações e as sessões que lhe cabe conduzir ou avaliar.' : 'Identifique uma necessidade individual ou planeie a mesma formação para várias pessoas.' }}</p>
    </div>
  </div>
</template>
