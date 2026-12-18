<script setup>
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import ProficiencyRoster from '@/Components/ProficiencyRoster.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { deadlineLabel, hasResult, outcomes, roundDraft, roundLabels, roundPayload } from '@/Utils/proficiencyRound.mjs'
import { FileDown, Upload } from '@lucide/vue'
import { useForm } from '@inertiajs/vue3'
import { computed, nextTick, ref } from 'vue'

defineOptions({ layout: Layout })
const props = defineProps({
  test: { type: Object, required: true },
  charts: { type: Object, default: () => ({}) },
  canEdit: { type: Boolean, default: false },
})

const form = useForm(roundDraft(props.test))
form.transform(roundPayload)
const importInput = ref(null)
const importForm = useForm({ file: null, revision: props.test.revision })
const busy = computed(() => form.processing || importForm.processing)
const error = computed(() => Object.values(importForm.errors)[0] || Object.values(form.errors)[0])
const classifications = outcomes.map(value => ({ value, label: roundLabels[value] }))
const resultCount = computed(() => form.participants.reduce((total, person) => total + person.results.filter(hasResult).length, 0))
const savedScores = computed(() => Boolean(props.charts.z_scores?.categories?.length))
const notice = ref(null)

function refresh({ props }) {
  form.defaults(roundDraft(props.test))
  form.resetAndClearErrors()
  importForm.clearErrors()
  importForm.revision = props.test.revision
}

function submit() {
  if (!props.canEdit || form.conflict || busy.value || !form.isDirty) return
  importForm.clearErrors()
  form.put(route('proficiency_tests.results.update', props.test.id), {
    preserveScroll: true,
    onSuccess: refresh,
    onError: () => nextTick(() => notice.value?.focus()),
    onNetworkError: () => form.setError('request', 'Ligação interrompida. O rascunho foi preservado.'),
    onHttpException: () => form.setError('request', 'Não foi possível guardar os resultados.'),
  })
}

function importResults() {
  if (!props.canEdit || form.isDirty || form.conflict || busy.value || !importForm.file) return
  importForm.post(route('proficiency_tests.results.import', props.test.id), {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: refresh,
    onError: () => nextTick(() => notice.value?.focus()),
    onNetworkError: () => importForm.setError('file', 'Ligação interrompida. Verifique a ronda antes de reenviar.'),
    onHttpException: () => importForm.setError('file', 'Não foi possível importar a folha de resultados.'),
    onFinish: () => { importForm.file = null },
  })
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :trail="[{ title: 'Ensaios de proficiência', url: route('proficiency_tests.index') }, { title: test.round_reference || 'Resultados da ronda' }]"
      :title="test.name" :lede="[test.provider_name, test.scope].filter(Boolean).join(' · ')">
      <template #badges>
        <span class="ds-badge ds-badge-info">{{ roundLabels[test.status] || 'Sem estado' }}</span>
      </template>
      <template #actions>
        <a :href="route('proficiency_tests.results.template', test.id)" class="ds-button ds-button-secondary">
          <FileDown class="size-4" aria-hidden="true" /> Descarregar modelo
        </a>
        <button v-if="canEdit" type="button" class="ds-button ds-button-secondary" :disabled="busy || form.isDirty || form.conflict"
          :aria-describedby="form.isDirty ? 'round-state' : undefined" @click="importInput.click()">
          <Upload class="size-4" aria-hidden="true" /> {{ importForm.processing ? 'A importar…' : 'Importar resultados' }}
        </button>
        <FileInput v-if="canEdit" ref="importInput" accept=".xlsx,.xls,.csv,.txt" class="hidden" aria-label="Folha de resultados"
          @change="importForm.file = $event.target.files?.[0] ?? null; $event.target.value = ''" />
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div class="pl-cell"><dt class="pl-k pl-muted">Tipo</dt><dd class="pl-cell-text">{{ roundLabels[test.scheme_type] || '—' }}</dd></div>
      <div class="pl-cell"><dt class="pl-k pl-muted">Papel</dt><dd class="pl-cell-text">{{ roundLabels[test.role] || '—' }}</dd></div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Prazo</dt>
        <dd class="pl-cell-text">
          {{ formatDate(test.deadline_date) }}
          <span class="block text-sm" :class="test.deadline_state === 'overdue' ? 'text-[var(--pl-bad)]' : 'pl-muted'">{{ deadlineLabel(test) }}</span>
        </dd>
      </div>
      <div class="pl-cell"><dt class="pl-k pl-muted">Maior |z| guardado</dt><dd class="pl-cell-text">{{ test.performance_summary?.max_abs_z_score ?? '—' }}</dd></div>
    </dl>

    <p v-if="error" ref="notice" class="ds-field-error" role="alert" tabindex="-1">{{ error }}</p>
    <p v-if="!canEdit" class="ds-badge ds-badge-neutral">Apenas consulta</p>

    <form class="space-y-6" @submit.prevent="submit">
      <fieldset :disabled="!canEdit || busy" class="min-w-0 space-y-6">
        <ProficiencyRoster :form="form" :can-edit="canEdit" />

        <section class="ds-panel overflow-hidden">
          <header class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--pl-line)] p-4">
            <h2 class="text-base font-semibold">Resultados por participante</h2>
            <span class="pl-muted text-sm tabular-nums">{{ resultCount }} de {{ form.participants.length * form.parameters.length }}</span>
          </header>
          <p v-if="!form.participants.length || !form.parameters.length" class="pl-muted p-5 text-sm">
            {{ canEdit ? 'Adicione pelo menos um participante e um parâmetro para registar resultados.' : 'Sem resultados registados.' }}
          </p>
          <article v-for="(person, index) in form.parameters.length ? form.participants : []" :key="index" class="border-b border-[var(--pl-line)] p-4 last:border-0">
            <h3 class="text-sm font-semibold">{{ [person.code, person.name].filter(Boolean).join(' · ') || `Participante ${index + 1}` }}</h3>
            <div class="ds-table-shell mt-4 overflow-x-auto">
              <DataTable class="w-full text-sm">
                <thead><tr>
                  <th scope="col">Parâmetro</th><th scope="col">Resultado</th><th scope="col">Unidade</th>
                  <th scope="col">Valor atribuído</th><th scope="col">z-score</th><th scope="col" class="sm:min-w-48">Classificação</th><th scope="col">Observações</th>
                </tr></thead>
                <tbody>
                  <tr v-for="(cell, column) in person.results" :key="column">
                    <td class="font-semibold">{{ form.parameters[column].name || form.parameters[column].code || '—' }}</td>
                    <td><BaseInput v-model="cell.value" :aria-label="`Resultado de ${form.parameters[column].name || form.parameters[column].code}`" /></td>
                    <td><BaseInput v-model="cell.unit" aria-label="Unidade do resultado" :placeholder="cell.recorded ? undefined : form.parameters[column].unit" /></td>
                    <td><BaseInput v-model="cell.assigned_value" type="number" step="any" aria-label="Valor atribuído ao resultado"
                      :placeholder="cell.recorded ? undefined : String(form.parameters[column].assigned_value ?? '')" /></td>
                    <td><BaseInput v-model="cell.z_score" type="number" step="any" aria-label="z-score do resultado" /></td>
                    <td><BaseSelect v-model="cell.outcome" :disabled="!canEdit || busy" :options="classifications" aria-label="Classificação do resultado" /></td>
                    <td><BaseInput v-model="cell.notes" aria-label="Observações do resultado" maxlength="2000" /></td>
                  </tr>
                </tbody>
              </DataTable>
            </div>
          </article>
        </section>

        <section class="ds-panel grid gap-4 p-5 sm:grid-cols-2">
          <h2 class="text-base font-semibold sm:col-span-2">Avaliação da ronda</h2>
          <BaseSelect v-model="form.outcome" :options="classifications" :disabled="!canEdit || busy" label="Resultado global" :error="form.errors.outcome" />
          <BaseInput v-model="form.z_score" type="number" min="-10" max="10" step="any" label="z-score global" :error="form.errors.z_score" />
          <BaseTextarea v-model="form.corrective_actions" label="Acções correctivas" :rows="4" :error="form.errors.corrective_actions" />
          <BaseTextarea v-model="form.notes" label="Notas e evidências" :rows="4" :error="form.errors.notes" />
        </section>
      </fieldset>

      <NextStepBar v-if="canEdit" label="Ronda" class="pl-nextbar-inline">
        <span id="round-state" role="status">{{ form.isDirty ? 'Guarde antes de importar.' : 'Sem alterações por guardar' }}</span>
        <template #actions>
          <button type="submit" class="ds-button ds-button-primary" :disabled="busy || form.conflict || !form.isDirty">
            {{ form.processing ? 'A guardar…' : 'Guardar resultados' }}
          </button>
        </template>
      </NextStepBar>
    </form>

    <section v-if="savedScores || test.participants?.length" class="grid gap-4 lg:grid-cols-3" aria-label="Desempenho guardado">
      <article v-if="savedScores" class="pl-panel min-w-0 p-4 lg:col-span-3">
        <h2 class="text-base font-semibold">z-scores guardados por participante e parâmetro</h2>
        <PlanoChart kind="column" label="z-scores por participante e parâmetro" :categories="charts.z_scores.categories"
          :series="charts.z_scores.series" format="decimal" :height="300"
          :reference="[{ value: 3, label: '+3 acção', tone: 'bad' }, { value: 2, label: '+2 alerta', tone: 'warn' }, { value: -2, label: '−2 alerta', tone: 'warn' }, { value: -3, label: '−3 acção', tone: 'bad' }]" />
      </article>
      <article v-if="savedScores" class="pl-panel min-w-0 p-4">
        <h2 class="text-base font-semibold">Desempenho por z-score</h2>
        <PlanoChart kind="donut" label="Resultados por desempenho" :categories="charts.performance?.labels ?? []"
          :series="[{ name: 'Resultados', data: charts.performance?.series ?? [] }]" :height="240" />
      </article>
      <article class="pl-panel min-w-0 p-4" :class="savedScores ? 'lg:col-span-2' : 'lg:col-span-3'">
        <h2 class="text-base font-semibold">Estado dos participantes</h2>
        <PlanoChart kind="bar" label="Participantes por estado" :categories="charts.participant_status?.labels ?? []"
          :series="[{ name: 'Participantes', data: charts.participant_status?.series ?? [] }]" :height="240" />
      </article>
    </section>

    <ConfirmDialog v-if="importForm.file" variant="question" title="Importar resultados?" confirm="Importar"
      :description="`A folha ${importForm.file.name} actualiza os valores identificados pelo participante e pelo parâmetro. As restantes linhas serão mantidas.`"
      @canceled="importForm.file = null" @confirmed="importResults" />
  </div>
</template>
