<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import AuditEvidenceFiles from '@/Pages/QMS/partials/AuditEvidenceFiles.vue'
import { laboratoryDate } from '@/Utils/presentation.mjs'
import { stageOrder, stages } from '@/Utils/proficiencyRound.mjs'

/** Moving a round to another stage, with the date and the proof of what happened. */
const props = defineProps({
  round: { type: Object, required: true },
  status: { type: String, required: true },
  conditions: { type: Object, required: true },
})
const emit = defineEmits(['closed'])
const back = computed(() => stageOrder.indexOf(props.status) < stageOrder.indexOf(props.round.status))
const guide = {
  in_progress: { on: 'Recebida em', note: 'Observações da recepção' },
  completed: { on: 'Enviados em', note: 'Como foram enviados', text: 'Depois de enviados, os valores deixam de poder ser alterados sem voltar atrás com um motivo. Anexe o comprovativo do envio.' },
  reviewed: { on: 'Relatório de', note: 'Conclusões do relatório', text: 'Anexe o relatório do provedor.' },
  closed: { on: 'Fechada em', note: 'Conclusão', text: 'A ronda fica como evidência e só volta a ser alterada se for reaberta.' },
}[props.status] ?? { on: 'Data', note: 'Nota' }
const title = back.value ? (props.round.status === 'closed' ? 'Reabrir a ronda' : `Voltar a «${stages[props.status].label}»`) : stages[props.round.status].action
const form = useForm({ status: props.status, revision: props.round.revision, on: laboratoryDate(new Date()), note: '', condition: '', reason: '', attachment_files: [] })
const general = computed(() => Object.keys(form.errors).filter(key => !['on', 'note', 'condition', 'reason'].includes(key) && !key.startsWith('attachment_files')))
const submit = () => form.post(route('proficiency_tests.advance', props.round.id), { preserveScroll: true, onSuccess: () => emit('closed') })
</script>

<template>
  <FormPanel :form="form" :title="title" :description="round.round_reference" :save="title" :general="general" @submit="submit" @closed="emit('closed')">
    <BaseTextarea v-if="back" v-model="form.reason" label="Motivo" hint="Fica no histórico da ronda." required :rows="3" maxlength="2000" :error="form.errors.reason" />
    <template v-else>
      <p v-if="guide.text" class="text-sm text-[var(--pl-muted)]">{{ guide.text }}</p>
      <BaseInput v-model="form.on" type="date" :label="guide.on" :max="laboratoryDate(new Date())" required :error="form.errors.on" />
      <BaseSelect v-if="status === 'in_progress' && round.role !== 'organizer'" v-model="form.condition" label="Estado da amostra" :error="form.errors.condition">
        <option value="">Não avaliado</option>
        <option v-for="(label, key) in conditions" :key="key" :value="key">{{ label }}</option>
      </BaseSelect>
      <p v-if="form.condition === 'rejected'" class="pl-banner pl-banner-warn text-sm">Peça outra amostra ao provedor antes de ensaiar.</p>
      <BaseTextarea v-model="form.note" :label="guide.note" :rows="3" maxlength="2000" :error="form.errors.note" />
      <AuditEvidenceFiles v-model="form.attachment_files" :form="form" :disabled="form.processing" />
    </template>
  </FormPanel>
</template>
