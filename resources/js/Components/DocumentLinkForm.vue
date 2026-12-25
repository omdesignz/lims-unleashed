<script setup>
import { computed, onUnmounted, watch } from 'vue'
import { useForm, useHttp } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import Combobox from '@/Components/combobox.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  panel: { type: Object, required: true },
  operation: { type: String, required: true },
  entry: { type: Object, default: null },
})
const emit = defineEmits(['closed'])
const lookup = useHttp({})
const linking = props.operation === 'link'
const answering = props.operation === 'respond'
const fromFile = !props.panel.source
const initial = props.entry?.source ?? props.panel.source
const form = useForm({
  source_type: initial?.type ?? Object.keys(props.panel.types)[0], choice: null,
  reason: '', purpose: 'reference', due_on: shiftCalendarDay(props.panel.today, 14),
})
const document = computed(() => props.entry?.issued ?? props.panel.document ?? form.choice?.record)
const source = computed(() => initial ?? form.choice?.record)
const title = linking ? 'Associar documento' : answering ? 'Responder ao pedido' : 'Retirar ligação'
const save = computed(() => linking ? (form.purpose === 'change' ? 'Pedir revisão' : 'Associar') : answering ? 'Registar resposta' : 'Retirar')
const reason = computed(() => linking ? (form.purpose === 'change' ? 'O que precisa de ser revisto' : 'Como se aplica esta revisão') : answering ? 'Fundamento e evidência da decisão' : 'Motivo da retirada')

async function choices(term) {
  const values = { context_lab_id: props.panel.lab_id, source_type: form.source_type, term,
    ...(fromFile ? { file_id: props.panel.document.id } : { source_id: props.panel.source.id }) }
  const rows = await lookup.get(route('file-manager.links.search', values))
  return rows.map(record => ({
    value: record.id, label: [record.reference, record.name].filter(Boolean).join(' · '),
    optionDetail: fromFile ? props.panel.types[record.type] : record.revision + ' em vigor', record,
  }))
}
watch(() => form.source_type, type => {
  form.choice = null
  if (type === 'audit') form.purpose = 'reference'
  form.clearErrors()
})
onUnmounted(() => lookup.cancel())

function submit() {
  if (linking && !form.choice?.record) return form.setError('choice', 'Escolha um registo da lista.')
  const record = source.value
  const edition = document.value
  form.transform(data => ({
    context_lab_id: props.panel.lab_id, operation: props.operation,
    source_type: record.type, source_id: record.id, reason: data.reason,
    file_id: props.entry?.file_id ?? edition.id, version_id: edition?.version_id ?? null,
    ...(linking ? { source_revision: record.revision, purpose: data.purpose, due_on: data.purpose === 'change' ? data.due_on : null }
      : { link_id: props.entry.id }),
  })).post(route('file-manager.links.store'), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :general="['version_id', 'source_id', 'source_type', 'source_revision', 'context_lab_id', 'file_id', 'operation', 'link_id', 'purpose']" @submit="submit" @closed="emit('closed')">
    <div class="grid gap-1 text-sm">
      <strong class="wrap-anywhere">{{ fromFile ? panel.document?.name || entry?.name : initial.name }}</strong>
      <p class="pl-muted">{{ fromFile ? [panel.document?.reference || entry?.reference, panel.document?.revision || entry?.revision].filter(Boolean).join(' · ') : initial.reference }}</p>
    </div>
    <template v-if="linking">
      <BaseSelect v-if="fromFile" v-model="form.source_type" label="Origem">
        <option v-for="(label, value) in panel.types" :key="value" :value="value">{{ label }}</option>
      </BaseSelect>
      <Combobox :key="form.source_type" v-model="form.choice" :load-options="choices" :title-label="fromFile ? 'Registo da qualidade' : 'Documento em vigor'" :placeholder="fromFile ? 'Procurar por referência ou assunto' : 'Procurar por número ou título'" :has-error="form.errors.choice || false" required />
      <p v-if="form.choice && document" class="text-sm">{{ document.revision }} · A ligação guarda esta revisão, mesmo quando for substituída.</p>
      <fieldset v-if="form.source_type !== 'audit'" class="pl-choices">
        <legend class="ds-field-label mb-2">Finalidade</legend>
        <label class="pl-choice"><RadioInput v-model="form.purpose" name="purpose" value="reference" /><span><strong>Referência</strong><small>Identifica o documento utilizado como critério ou evidência.</small></span></label>
        <label class="pl-choice"><RadioInput v-model="form.purpose" name="purpose" value="change" /><span><strong>Pedir revisão</strong><small>Exige uma resposta documentada antes de concluir o seguimento ou confirmar a eficácia.</small></span></label>
      </fieldset>
      <p v-else class="text-sm pl-muted">O documento serve de referência para a auditoria. Para pedir uma alteração, abra uma constatação.</p>
      <BaseInput v-if="form.purpose === 'change'" v-model="form.due_on" label="Responder até" type="date" :min="panel.today" required :error="form.errors.due_on" />
    </template>
    <template v-else>
      <p class="text-sm whitespace-pre-line wrap-anywhere"><strong>{{ entry.source.reference }} · {{ entry.revision }}</strong><br>{{ entry.reason }}</p>
      <p v-if="answering" class="text-sm">{{ ['revised', 'issued'].includes(entry.evidence) ? 'A ' + entry.issued.revision + ' entrou em vigor. Indique como respondeu ao pedido.' : 'Foi registada uma revisão sem alterações. Explique por que o conteúdo actual continua adequado.' }}</p>
      <p v-else class="text-sm pl-muted">A ligação e o motivo da retirada ficam no histórico. O documento mantém-se disponível.</p>
    </template>
    <BaseTextarea v-model="form.reason" :label="reason" :rows="4" required maxlength="2000" :error="form.errors.reason" />
  </FormPanel>
</template>
