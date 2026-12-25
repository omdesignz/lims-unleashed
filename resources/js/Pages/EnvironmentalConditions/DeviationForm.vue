<script setup>
import { computed, onUnmounted } from 'vue'
import { X } from '@lucide/vue'
import { useForm, useHttp } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import Combobox from '@/Components/combobox.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import RadioInput from '@/Components/base/RadioInput.vue'
import AuditEvidenceFiles from '@/Pages/QMS/partials/AuditEvidenceFiles.vue'
import { formatDate, laboratoryDate } from '@/Utils/presentation.mjs'
import { place } from '@/Support/environment.mjs'
import ReadingValues from './ReadingValues.vue'

const props = defineProps({
  operation: { type: String, required: true },
  reading: { type: Object, required: true },
  deviation: { type: Object, required: true },
  plan: { type: Object, default: null },
  recovery: { type: Object, default: null },
  lot: { type: Object, default: null },
  lots: { type: Array, required: true },
  team: { type: Array, required: true },
  can: { type: Object, required: true },
  contextLabId: { type: Number, required: true },
})
const emit = defineEmits(['closed'])
const labels = {
  contain: ['Conter o desvio', 'Registar contenção'],
  assign: ['Responsável e prazo', 'Guardar alterações'],
  investigate: ['Investigar e corrigir', 'Registar investigação'],
  verify: ['Confirmar recuperação', 'Confirmar recuperação'],
  impact: ['Avaliar lotes de CQ', 'Sinalizar lotes'],
  exclude: ['Excluir impacto no lote', 'Registar exclusão'],
  link: ['Associar não conformidade', 'Associar dossier'],
  return: ['Solicitar nova correcção', 'Devolver à investigação'],
  reopen: ['Reabrir o desvio', 'Reabrir investigação'],
}
const [title, save] = labels[props.operation]
const form = useForm({
  operation: props.operation, context_lab_id: props.contextLabId, revision: props.deviation.revision,
  owner_id: props.deviation.owner_id ?? props.plan?.owner_id ?? '', due_on: props.deviation.due_on ?? '',
  affected_from: laboratoryDate(props.reading.recorded_at, true), containment: '', impact: '', choices: [],
  cause: '', correction: '', corrected_at: laboratoryDate(new Date(), true), disposition: props.deviation.has_case ? 'escalate' : '',
  rationale: '', verification: '', reason: '', dossier: null, attachment_files: [],
})
const evidence = props.recovery ? { recovery_id: props.recovery.id, recovery_revision: props.recovery.revision } : {}
const lookup = useHttp({})
const linked = new Set(props.lots.filter(row => !row.excluded_at).map(row => row.lot_id))
async function choices(q) {
  const kind = props.operation === 'link' ? 'case' : 'lot'
  const records = await lookup.get(route('environmental-conditions.deviations.choices', { kind, q }))
  const excluded = new Set([...linked, ...form.choices.map(row => row.value)])
  return records.filter(row => kind === 'case' || !excluded.has(row.id)).map(row => ({
    value: row.id, label: row.label, optionDetail: row.received_at || '', revision: row.revision,
  }))
}
function addLot(lot) {
  if (!lot || form.choices.some(item => item.value === lot.value)) return
  form.choices.push(lot)
  form.clearErrors('lot_ids')
}
onUnmounted(() => lookup.cancel())
const general = computed(() => Object.keys(form.errors).filter(key => !key.startsWith('attachment_files')))
function submit() {
  form.clearErrors()
  if (props.operation === 'link' && !form.dossier) return form.setError('non_conformity_id', 'Escolha o dossier.')
  if (props.operation === 'impact' && !form.choices.length) return form.setError('lot_ids', 'Escolha pelo menos um lote.')
  if (props.operation === 'investigate' && !form.disposition) return form.setError('disposition', 'Indique como o desvio vai ser tratado.')
  form.transform(({ choices, dossier, ...data }) => ({
    ...data, lot_ids: choices.map(row => row.value),
    ...(props.operation === 'exclude' ? { impact_id: props.lot.id } : {}),
    ...(props.operation === 'verify' ? evidence : {}),
    ...(props.operation === 'link' ? { non_conformity_id: dossier.value, case_revision: dossier.revision } : {}),
  })).post(route('environmental-conditions.deviations.work', props.reading.id), {
    preserveScroll: props.operation === 'verify' ? 'errors' : true, onSuccess: () => emit('closed'),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="place(reading) + ' · AMB-' + reading.id" :general="general" @submit="submit" @closed="emit('closed')">
    <template v-if="['assign', 'contain'].includes(operation)">
      <BaseSelect v-model="form.owner_id" label="Responsável pelo seguimento" placeholder="Escolher pessoa" :error="form.errors.owner_id" required>
        <option v-for="member in team" :key="member.id" :value="member.id">{{ member.name }}</option>
      </BaseSelect>
      <BaseInput v-model="form.due_on" type="date" label="Prazo de verificação" :min="laboratoryDate(new Date())" required :error="form.errors.due_on" />
    </template>
    <template v-if="operation === 'contain'">
      <BaseTextarea v-model="form.containment" label="Medidas imediatas" hint="O que fez para limitar o impacto?" required :rows="3" maxlength="5000" :error="form.errors.containment" />
      <BaseInput v-model="form.affected_from" type="datetime-local" label="Possível impacto desde" :max="laboratoryDate(reading.recorded_at, true)" required :error="form.errors.affected_from" />
      <BaseTextarea v-model="form.impact" label="Avaliação do impacto" hint="Identifique o trabalho e os resultados a rever ou justifique a ausência de impacto." required :rows="3" maxlength="5000" :error="form.errors.impact" />
    </template>
    <div v-if="['contain', 'impact'].includes(operation) && can.lots" class="grid gap-2">
      <Combobox :key="form.choices.length" :model-value="null" :load-options="choices" title-label="Lotes de CQ afectados"
        :placeholder="form.choices.length ? 'Adicionar outro lote' : 'Pesquisar por lote, nome ou código'" no-results-label="Sem outros lotes para esta pesquisa."
        :has-error="form.errors.lot_ids || false" :disable-input="form.processing" @update:model-value="addLot" />
      <ul v-if="form.choices.length" aria-label="Lotes seleccionados" class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)]">
        <li v-for="(row, index) in form.choices" :key="row.value" class="flex items-center justify-between gap-2 pl-3 text-sm">
          <span class="min-w-0 wrap-anywhere">{{ row.label }}</span>
          <button type="button" class="ds-icon-button shrink-0" :aria-label="'Remover ' + row.label" :disabled="form.processing" @click="form.choices.splice(index, 1)">
            <X class="size-4" aria-hidden="true" />
          </button>
        </li>
      </ul>
      <p class="pl-muted text-sm">A libertação e o registo de tendência ficam bloqueados nos lotes seleccionados. Uma decisão anterior permanece no histórico.</p>
    </div>
    <p v-if="operation === 'exclude'" class="pl-banner pl-banner-warn text-sm">
      {{ lot.code }} · {{ lot.name }}. A sinalização continuará no histórico. O lote mantém a revisão técnica.
    </p>
    <template v-if="operation === 'investigate'">
      <BaseTextarea v-model="form.cause" label="Causa identificada" required :rows="3" maxlength="5000" :error="form.errors.cause" />
      <BaseTextarea v-model="form.correction" label="Correcção aplicada" required :rows="3" maxlength="5000" :error="form.errors.correction" />
      <BaseInput v-model="form.corrected_at" type="datetime-local" label="Data e hora da correcção" required :min="laboratoryDate(deviation.correction_not_before, true)" :error="form.errors.corrected_at" />
      <fieldset v-if="!deviation.has_case" class="pl-choices">
        <legend class="ds-field-label mb-2">Seguimento</legend>
        <label class="pl-choice">
          <RadioInput v-model="form.disposition" name="disposition" value="local" />
          <span><strong>Tratamento local</strong><small>Justifique a decisão e confirme a recuperação com nova leitura.</small></span>
        </label>
        <label class="pl-choice">
          <RadioInput v-model="form.disposition" name="disposition" value="escalate" />
          <span><strong>Não conformidade</strong><small>Associe um dossier antes de confirmar a recuperação.</small></span>
        </label>
      </fieldset>
      <p v-else class="pl-banner text-sm">Este desvio já está associado a uma não conformidade.</p>
      <BaseTextarea v-model="form.rationale" label="Fundamento da decisão" required :rows="2" maxlength="5000" :error="form.errors.rationale" />
    </template>
    <template v-if="operation === 'verify'">
      <div class="grid gap-2">
        <h3 class="font-semibold">Leitura de confirmação · {{ formatDate(recovery.recorded_at, true) }}</h3>
        <ReadingValues :row="recovery" />
        <p class="text-sm pl-muted">A nova leitura cumpre os limites originais e os da própria medição. O CQ interno e a eficácia da não conformidade têm decisões próprias.</p>
      </div>
      <BaseTextarea v-model="form.verification" label="Evidência da recuperação" hint="Registe a conclusão e as condições para retomar o trabalho." required :rows="4" maxlength="5000" :error="form.errors.verification" />
    </template>
    <Combobox v-if="operation === 'link'" v-model="form.dossier" :load-options="choices" title-label="Não conformidade em aberto"
      placeholder="Número ou título do dossier" :has-error="form.errors.non_conformity_id || false" :disable-input="form.processing" />
    <p v-if="['return', 'reopen'].includes(operation)" class="pl-banner pl-banner-warn text-sm">O seguimento volta à investigação. As decisões anteriores ficam no histórico e os lotes afectados voltam a exigir revisão.</p>
    <BaseTextarea v-if="['assign', 'impact', 'exclude', 'link', 'return', 'reopen'].includes(operation)" v-model="form.reason"
      label="Justificação" required :rows="3" maxlength="5000" :error="form.errors.reason" />
    <AuditEvidenceFiles v-model="form.attachment_files" :form="form" :disabled="form.processing" />
  </FormPanel>
</template>
