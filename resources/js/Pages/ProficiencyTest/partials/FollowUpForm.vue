<script setup>
import { computed, onUnmounted } from 'vue'
import { X } from '@lucide/vue'
import { useForm, useHttp } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import RadioInput from '@/Components/base/RadioInput.vue'
import Combobox from '@/Components/combobox.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import AuditEvidenceFiles from '@/Pages/QMS/partials/AuditEvidenceFiles.vue'
import { counted, formatDate, laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'
import { recoveryOptions } from '@/Utils/proficiencyRound.mjs'

/** One step in the follow-up of a result that did not go well. */
const props = defineProps({
  operation: { type: String, required: true },
  row: { type: Object, required: true },
  round: { type: Object, required: true },
  followUp: { type: Object, required: true },
  lot: { type: Object, default: null },
})
const emit = defineEmits(['closed'])
const [title, save] = {
  assess: ['Avaliar o impacto', 'Registar avaliação'],
  assign: ['Responsável e prazo', 'Guardar'],
  impact: ['Sinalizar lotes de CQ', 'Sinalizar lotes'],
  exclude: ['Excluir impacto no lote', 'Registar exclusão'],
  investigate: ['Causa e correcção', 'Registar correcção'],
  link: ['Associar não conformidade', 'Associar dossier'],
  verify: ['Verificar a eficácia', 'Confirmar eficácia'],
  return: ['Pedir nova correcção', 'Devolver à investigação'],
  reopen: ['Reabrir o seguimento', 'Reabrir'],
}[props.operation]
const today = laboratoryDate(new Date())
const proofs = recoveryOptions(props.row).map(proof => ({ ...proof, key: `${proof.kind}-${proof.id}` }))
const form = useForm({
  operation: props.operation, key: props.row.key, context_lab_id: props.followUp.contextLabId, revision: props.followUp.revision,
  owner_id: props.row.owner_id ?? props.round.owner_id ?? '', due_on: props.row.due_on ?? shiftCalendarDay(today, 30),
  impact: '', lots: [], cause: '', correction: '', corrected_on: today, rationale: '', proof: proofs[0].key, verification: '', reason: '', dossier: null, attachment_files: [],
})
const lookup = useHttp({})
const proof = computed(() => proofs.find(item => item.key === form.proof))
const flagged = props.row.lots.filter(lot => !lot.excluded_at).map(lot => lot.lot_id)
async function choices(q) {
  const kind = props.operation === 'link' ? 'case' : 'lot'
  const taken = new Set([...flagged, ...form.lots.map(lot => lot.value)])
  return (await lookup.get(route('proficiency_tests.choices', { kind, q })))
    .filter(record => kind === 'case' || !taken.has(record.id))
    .map(record => ({ value: record.id, label: record.label, optionDetail: record.received_at || '', revision: record.revision }))
}
function addLot(lot) {
  if (!lot || form.lots.some(item => item.value === lot.value)) return
  form.lots.push(lot)
  form.clearErrors('lot_ids')
}
onUnmounted(() => lookup.cancel())
const shown = ['owner_id', 'due_on', 'impact', 'lot_ids', 'cause', 'correction', 'corrected_on', 'rationale', 'verification', 'reason', 'non_conformity_id']
const general = computed(() => Object.keys(form.errors).filter(key => !shown.includes(key) && !key.startsWith('attachment_files')))
const fields = {
  assess: data => ({ owner_id: data.owner_id, due_on: data.due_on, impact: data.impact, lot_ids: data.lots.map(lot => lot.value) }),
  assign: data => ({ owner_id: data.owner_id, due_on: data.due_on, reason: data.reason }),
  impact: data => ({ lot_ids: data.lots.map(lot => lot.value), reason: data.reason }),
  exclude: data => ({ impact_id: props.lot.id, reason: data.reason }),
  investigate: data => ({ cause: data.cause, correction: data.correction, corrected_on: data.corrected_on, rationale: data.rationale }),
  link: data => ({ non_conformity_id: data.dossier.value, case_revision: data.dossier.revision, reason: data.reason }),
  verify: data => ({ evidence: proof.value.kind, ...(proof.value.id ? { evidence_id: proof.value.id } : {}), verification: data.verification }),
  return: data => ({ reason: data.reason }),
  reopen: data => ({ reason: data.reason }),
}[props.operation]
function submit() {
  form.clearErrors()
  if (props.operation === 'link' && !form.dossier) return form.setError('non_conformity_id', 'Escolha o dossier.')
  if (props.operation === 'impact' && !form.lots.length) return form.setError('lot_ids', 'Escolha pelo menos um lote.')
  if (props.operation === 'verify' && proof.value.kind === 'document' && !form.attachment_files.length) return form.setError('attachment_files', 'Anexe o documento que mostra a recuperação.')
  form.transform(data => ({ operation: data.operation, key: data.key, context_lab_id: data.context_lab_id, revision: data.revision, attachment_files: data.attachment_files, ...fields(data) }))
    .post(route('proficiency_tests.follow_up', props.round.id), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="`${row.name} · ${round.round_reference}`" :general="general" @submit="submit" @closed="emit('closed')">
    <template v-if="operation === 'assess'">
      <p v-if="row.exposure?.results != null" class="pl-banner text-sm">
        <span v-if="row.exposure.since">Desde a última ronda satisfatória ({{ row.exposure.reference }}, {{ formatDate(row.exposure.since) }}) o laboratório aprovou {{ counted(row.exposure.results, 'resultado', 'resultados') }} deste parâmetro.</span>
        <span v-else>Não há uma ronda satisfatória anterior. O laboratório tem {{ counted(row.exposure.results, 'resultado aprovado', 'resultados aprovados') }} deste parâmetro.</span>
      </p>
      <BaseTextarea v-model="form.impact" label="Efeito nos resultados já emitidos" hint="Que resultados podem estar errados, em que gama e o que se faz com eles. Se nenhum, diga porquê." required :rows="4" maxlength="5000" :error="form.errors.impact" />
    </template>
    <div v-if="['assess', 'assign'].includes(operation)" class="pl-form-grid">
      <BaseSelect v-model="form.owner_id" label="Quem segue" placeholder="Escolher pessoa" required :error="form.errors.owner_id">
        <option v-for="member in followUp.team" :key="member.id" :value="member.id">{{ member.name }}</option>
      </BaseSelect>
      <BaseInput v-model="form.due_on" type="date" label="Concluir até" :min="today" required :error="form.errors.due_on" />
    </div>
    <div v-if="['assess', 'impact'].includes(operation) && followUp.can.lots" class="grid gap-2">
      <Combobox :key="form.lots.length" :model-value="null" :load-options="choices" title-label="Lotes de CQ afectados"
        :placeholder="form.lots.length ? 'Acrescentar outro lote' : 'Lote, nome ou código'" no-results-label="Sem outros lotes para esta pesquisa."
        :has-error="form.errors.lot_ids || false" :disable-input="form.processing" @update:model-value="addLot" />
      <ul v-if="form.lots.length" aria-label="Lotes seleccionados" class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)]">
        <li v-for="(item, index) in form.lots" :key="item.value" class="flex items-center justify-between gap-2 pl-3 text-sm">
          <span class="min-w-0 wrap-anywhere">{{ item.label }}</span>
          <button type="button" class="ds-icon-button shrink-0" :aria-label="`Retirar ${item.label}`" :disabled="form.processing" @click="form.lots.splice(index, 1)"><X aria-hidden="true" /></button>
        </li>
      </ul>
      <p class="ds-field-hint">Os lotes escolhidos voltam à revisão do CQ interno e não podem ser libertados até este seguimento terminar.</p>
    </div>
    <p v-if="operation === 'exclude'" class="pl-banner pl-banner-warn text-sm">{{ lot.code }} · {{ lot.name }}. A sinalização fica no histórico e o lote mantém a revisão técnica.</p>
    <template v-if="operation === 'investigate'">
      <BaseTextarea v-model="form.cause" label="Causa" required :rows="3" maxlength="5000" :error="form.errors.cause" />
      <BaseTextarea v-model="form.correction" label="Correcção" required :rows="3" maxlength="5000" :error="form.errors.correction" />
      <BaseInput v-model="form.corrected_on" type="date" label="Corrigido em" :max="today" required :error="form.errors.corrected_on" />
      <BaseTextarea v-model="form.rationale" label="Porque não é precisa uma não conformidade" required :rows="2" maxlength="5000" :error="form.errors.rationale" />
    </template>
    <template v-if="operation === 'verify'">
      <fieldset>
        <legend class="ds-field-label mb-2">O que mostra a recuperação</legend>
        <div class="pl-choices">
          <label v-for="item in proofs" :key="item.key" class="pl-choice"><RadioInput v-model="form.proof" name="recovery-proof" :value="item.key" /><span><strong>{{ item.label }}</strong><small>{{ item.note }}</small></span></label>
        </div>
        <p v-if="row.charts.some(chart => chart.since && !chart.since.clear)" class="ds-field-hint mt-2">Uma carta de controlo serve com {{ followUp.minimumPoints }} pontos depois da correcção, todos sob controlo.</p>
      </fieldset>
      <BaseTextarea v-model="form.verification" label="Conclusão" hint="O que a evidência mostra e porque chega." required :rows="3" maxlength="5000" :error="form.errors.verification" />
    </template>
    <Combobox v-if="operation === 'link'" v-model="form.dossier" :load-options="choices" title-label="Não conformidade em aberto" placeholder="Número ou título do dossier"
      :has-error="form.errors.non_conformity_id || false" :disable-input="form.processing" />
    <p v-if="['return', 'reopen'].includes(operation)" class="pl-banner pl-banner-warn text-sm">O caso volta à investigação. O que já foi registado fica no histórico e os lotes sinalizados voltam a pedir revisão.</p>
    <BaseTextarea v-if="['assign', 'impact', 'exclude', 'link', 'return', 'reopen'].includes(operation)" v-model="form.reason" label="Motivo" required :rows="3" maxlength="5000" :error="form.errors.reason" />
    <AuditEvidenceFiles v-model="form.attachment_files" :form="form" :disabled="form.processing" />
  </FormPanel>
</template>
