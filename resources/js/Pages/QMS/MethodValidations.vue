<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, ClipboardList, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import ValidationForm from './partials/ValidationForm.vue'
import { due, filterStudies, queues, range, stages } from '@/Support/methodValidation.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  validations: { type: Array, required: true }, characteristics: Object, kinds: Object, starters: Object, expressions: Object,
  people: Array, parameters: Array, actorId: Number, labId: Number, today: String, canManage: Boolean, archive: Boolean, archivedCount: Number,
})
const creating = ref(false)
const search = ref('')
const state = ref(null)
const late = ref(false)
const cells = computed(() => queues.map(([key, label, tone, group]) => ({
  key, label, tone, value: props.validations.filter(item => group.includes(item.stage)).length,
})))
const shown = computed(() => filterStudies(props.validations, state.value, search.value, late.value))
const complete = item => item.progress.filter(row => item.status === 'draft' ? row.planned : row.meets === true).length
const openLabel = (item, study) => item.status === 'draft' ? (study.planned ? 'critério definido' : 'sem critério') :
  study.meets === null ? 'por concluir' : study.meets ? 'cumpre' : 'não cumpre'
function clear() {
  search.value = ''
  late.value = false
  state.value = null
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader :title="archive ? 'Estudos arquivados' : 'Validação de métodos'" :trail="[{ title: 'Validação de métodos' }]"
      :lede="archive ? 'Histórico para consulta. Estes estudos estão fora de uso.' : 'Planeie verificações e validações, acompanhe os resultados e reveja os métodos aprovados.'">
      <template v-if="canManage || archive || archivedCount" #actions>
        <Link v-if="archive" :href="route('method-validations.index')" class="ds-button ds-button-secondary">Estudos activos</Link>
        <Link v-else-if="archivedCount" :href="route('method-validations.index', { archived: 1 })" class="ds-button ds-button-secondary">Arquivo ({{ archivedCount }})</Link>
        <button v-if="canManage && !archive" type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" class="size-4" /> Novo estudo</button>
      </template>
    </PageHeader>
    <div v-if="!validations.length" class="ds-empty-state grid justify-items-start gap-3 p-6">
      <ClipboardList aria-hidden="true" class="size-6 text-[var(--pl-muted)]" />
      <p class="font-semibold">{{ archive ? 'Ainda sem estudos arquivados' : 'Ainda sem estudos' }}</p>
      <p v-if="!archive" class="max-w-xl text-sm text-[var(--pl-muted)]">Comece com uma verificação de um método normalizado ou planeie a validação de um método novo ou adaptado.</p>
    </div>
    <template v-else>
      <StateCells v-if="!archive" :items="cells" :model-value="state" label="Estado dos estudos" @update:model-value="state = state === $event ? null : $event" />
      <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
        <div class="w-full min-w-0 sm:w-96"><BaseInput v-model="search" type="search" label="Procurar" placeholder="Método, parâmetro, matriz ou responsável" class="w-full" /></div>
        <label v-if="!archive" class="flex min-h-11 items-center gap-2 text-sm"><CheckboxInput v-model="late" class="size-4" /> Só em atraso</label>
        <button v-if="search || state || late" type="button" class="ds-button ds-button-ghost" @click="clear">Limpar filtros</button>
        <span class="ml-auto py-2 text-sm text-[var(--pl-muted)]" role="status">{{ counted(shown.length, 'estudo', 'estudos') }}</span>
      </div>
      <ul v-if="shown.length" class="mv" aria-label="Estudos de métodos">
        <li v-for="item in shown" :key="item.id">
          <div class="min-w-0">
            <small>{{ [item.reference, kinds[item.kind], item.plan_version ? 'Plano v' + item.plan_version : null].filter(Boolean).join(' · ') }}</small>
            <Link :href="route('method-validations.show', item.id)" class="mv-title">{{ item.title }} <ArrowUpRight aria-hidden="true" class="hidden size-3.5 sm:inline" /></Link>
            <small>{{ [item.method, item.parameter?.name, item.matrix, range(item)].filter(Boolean).join(' · ') }}</small>
          </div>
          <div class="min-w-0">
            <span v-if="item.progress.length" class="text-sm">{{ item.status === 'draft' ? 'Definidos' : 'Cumpridos' }} · {{ complete(item) }} de {{ counted(item.progress.length, 'critério', 'critérios') }}</span>
            <span v-else class="text-sm text-[var(--pl-muted)]">Sem critérios definidos</span>
            <ol v-if="item.progress.length" class="mv-progress">
              <li v-for="row in item.progress" :key="row.id" :data-state="item.status === 'draft' ? row.planned ? 'planned' : null : row.meets"
                :title="row.name + ' · ' + openLabel(item, row)"><span class="sr-only">{{ row.name }} · {{ openLabel(item, row) }}</span></li>
            </ol>
            <small>{{ item.responsible || 'Sem responsável' }}</small>
          </div>
          <div class="mv-state">
            <StatusChip :tone="stages[item.stage].tone">{{ stages[item.stage].label }}</StatusChip>
            <small v-if="item.archived_at">Arquivado a {{ formatDate(item.archived_at) }}</small>
            <small v-else-if="due(item)" :class="{ 'text-[var(--pl-bad)]': item.late }">{{ item.late ? 'Em atraso desde' : item.status === 'approved' ? 'Rever até' : 'Concluir até' }} {{ formatDate(due(item)) }}</small>
            <small v-if="item.attention && ['submitted', 'review'].includes(item.stage)">Conferir evidências</small>
          </div>
        </li>
      </ul>
      <p v-else class="ds-empty-state grid gap-2 p-6 text-sm">Nenhum estudo corresponde aos filtros.</p>
    </template>
    <ValidationForm v-if="creating" :lab-id="labId" :actor-id="actorId" :kinds="kinds" :people="people" :parameters="parameters"
      :characteristics="characteristics" :starters="starters" :expressions="expressions" :today="today" @closed="creating = false" />
  </div>
</template>

<style scoped>
.mv { border-top: 1px solid var(--pl-line-strong); }
.mv > li { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) 182px; align-items: center; gap: 32px; border-bottom: 1px solid var(--pl-line); padding: 18px 0; overflow-wrap: anywhere; }
.mv small { display: block; font-size: var(--type-caption); }
.mv small:not([class*="pl-bad"]) { color: var(--pl-muted); }
.mv-title { display: inline-block; margin: 4px 0; font-size: var(--type-body); font-weight: 600; }
.mv-title:hover { color: var(--pl-accent-text); }
.mv-progress { display: flex; gap: 3px; margin: 8px 0; }
.mv-progress > li { height: 6px; flex: 1; background: var(--pl-line); }
.mv-progress > [data-state="true"] { background: var(--pl-ok); }
.mv-progress > [data-state="false"] { background: var(--pl-bad); }
.mv-progress > [data-state="planned"] { background: var(--pl-accent); }
.mv-state { display: grid; justify-items: end; gap: 5px; text-align: right; }
@media (max-width: 860px) {
  .mv > li { grid-template-columns: minmax(0, 1fr) minmax(104px, 36%); gap: 12px; }
  .mv > li > :nth-child(2) { grid-column: 1 / -1; grid-row: 2; }
}
</style>
