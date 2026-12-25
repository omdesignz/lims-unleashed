<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FileDown, Plus, RotateCcw } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import CompetenceForm from './partials/CompetenceForm.vue'
import CompetenceGrid from './partials/CompetenceGrid.vue'
import TrainingQueue from './partials/TrainingQueue.vue'
import { initialCompetenceView, renewalRows } from '@/Support/competence.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })
const props = defineProps({
  people: { type: Array, required: true }, capabilities: { type: Array, required: true }, authorizations: { type: Array, default: () => [] },
  plans: { type: Array, required: true }, labId: Number, operatorId: Number, today: String, activities: Object, methods: Object,
  departments: Array, sourceTypes: [Object, Array], canEdit: Boolean, canViewMatrix: Boolean, readOnly: Boolean, personal: Boolean, personalName: String,
  prefill: { type: Object, default: null }, view: { type: String, default: null },
})
const title = computed(() => props.personal ? 'A minha formação' : 'Matriz de competências')
const start = ref(props.prefill)
const tab = ref(initialCompetenceView(props))
const openCount = computed(() => props.plans.filter(row => row.open).length)
const search = ref('')
const upcoming = row => row.monitoring_status.startsWith('expiring') || ['expired', 'suspended'].includes(row.monitoring_status)
const onlyUpcoming = ref(props.authorizations.some(upcoming))
const dueCount = computed(() => props.authorizations.filter(upcoming).length)
const participants = computed(() => props.personal ? [{ id: props.operatorId, name: props.personalName }] : props.people)
const rows = computed(() => renewalRows(props.authorizations, props.plans, participants.value, props.activities, search.value).filter(row => !onlyUpcoming.value || upcoming(row)))
const validity = {
  suspended: ['Suspensa', 'bad'], expired: ['Caducada', 'bad'], expiring_critical: ['Até 30 dias', 'bad'], expiring_soon: ['Até 60 dias', 'wait'],
  active: ['Em vigor', 'ok'], scheduled: ['Programada', 'neutral'],
}
</script>

<template>
  <div class="pl-page min-w-0 space-y-6" data-template="queue">
    <PageHeader :title="title" :trail="[{ title }]" :lede="personal ? 'Formações em que participa, sessões que orienta e competências que lhe cabe avaliar.' : 'Planeie a formação, acompanhe as avaliações e confirme quem pode exercer cada actividade.'">
      <template #actions>
        <Link v-if="personal && canViewMatrix" class="ds-button ds-button-secondary" :href="route('competence-matrix.index')">Ver matriz</Link>
        <a v-if="!personal && capabilities.length" :href="route('competence-matrix.pdf')" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> Matriz em PDF</a>
        <button v-if="canEdit" type="button" class="ds-button ds-button-primary" @click="start = {}"><Plus aria-hidden="true" class="size-4" /> Nova formação</button>
      </template>
    </PageHeader>
    <div v-if="!personal || authorizations.length" class="pl-tabs flex-wrap" role="group" aria-label="Vistas de competência">
      <button type="button" class="pl-tab" :aria-pressed="tab === 'training'" @click="tab = 'training'">Formação <span v-if="openCount" class="pl-num">{{ openCount }} em curso</span></button>
      <button v-if="!personal" type="button" class="pl-tab" :aria-pressed="tab === 'matrix'" @click="tab = 'matrix'">Cobertura <span class="pl-num">{{ capabilities.length }}</span></button>
      <button type="button" class="pl-tab" :aria-pressed="tab === 'renewals'" @click="tab = 'renewals'">{{ personal ? 'As minhas autorizações' : 'Autorizações' }} <span v-if="dueCount" class="pl-num">{{ dueCount }} a rever</span></button>
    </div>
    <TrainingQueue v-if="tab === 'training'" :plans="plans" :personal="personal" />
    <CompetenceGrid v-else-if="tab === 'matrix'" :can-edit="canEdit" :people="people" :capabilities="capabilities" @start="start = $event" />
    <div v-else class="grid min-w-0 gap-4">
      <div class="flex flex-wrap items-end gap-4">
        <div class="min-w-0 grow sm:max-w-sm"><BaseInput v-model="search" label="Procurar" type="search" :placeholder="personal ? 'Competência ou certificado' : 'Pessoa, competência ou certificado'" /></div>
        <label class="flex items-center gap-2 pb-2 text-sm"><CheckboxInput v-model="onlyUpcoming" class="ds-checkbox" /> Suspensas, caducadas ou a caducar em 60 dias</label>
        <span class="pl-muted pb-2 text-sm sm:ml-auto" role="status">{{ counted(rows.length, 'autorização', 'autorizações') }}</span>
      </div>
      <div v-if="rows.length" class="min-w-0 overflow-auto">
        <DataTable>
          <thead><tr><th>Pessoa e actividade</th><th>Âmbito</th><th>Evidência</th><th>Validade</th><th>Situação</th><th v-if="!personal">Seguimento</th></tr></thead>
          <tbody>
            <tr v-for="row in rows" :key="row.id">
              <td><Link v-if="row.plan_id" class="ds-link" :href="route('competence-plans.show', row.plan_id)">{{ row.name }}</Link><Link v-else-if="canEdit" class="ds-link" :href="route('users.edit', row.user_id)">{{ row.name }}</Link><strong v-else>{{ row.name }}</strong>
                <small class="block pl-muted wrap-anywhere">{{ row.label }}</small></td>
              <td>{{ row.department?.name || 'Todo o laboratório' }}</td>
              <td>{{ row.training_reference || 'Sem referência' }}<small v-if="row.training_completed_at" class="block pl-muted">{{ formatDate(row.training_completed_at) }}</small>
                <Link v-if="personal && row.renewal" class="ds-link block" :href="row.renewal.url">Ver renovação</Link></td>
              <td class="pl-num">{{ row.authorized_until ? formatDate(row.authorized_until) : 'Sem termo' }}<small v-if="row.authorized_from" class="block pl-muted">Desde {{ formatDate(row.authorized_from) }}</small></td>
              <td><StatusChip :tone="validity[row.monitoring_status]?.[1]">{{ validity[row.monitoring_status]?.[0] }}</StatusChip></td>
              <td v-if="!personal"><Link v-if="row.renewal" class="ds-link" :href="row.renewal.url">{{ row.renewal.reference }} · Em curso</Link>
                <Link v-else-if="canEdit && row.capability !== '*'" class="ds-table-action" :href="route('competence-matrix.index', { renew: row.id })"><RotateCcw aria-hidden="true" /> Renovar</Link><span v-else>—</span></td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <div v-else class="ds-empty-state grid justify-items-start gap-2 p-5 text-sm">
        <p>{{ authorizations.length ? 'Não há autorizações com estes critérios.' : 'Ainda não há autorizações neste laboratório.' }}</p>
        <button v-if="search || onlyUpcoming" type="button" class="ds-link" @click="search = ''; onlyUpcoming = false">Limpar filtros</button>
        <button v-else-if="canEdit" type="button" class="ds-link" @click="start = {}">Registar necessidade</button>
      </div>
    </div>
    <CompetenceForm v-if="start && canEdit" :context="props" operation="identify" :initial="start" @closed="start = null" />
  </div>
</template>
