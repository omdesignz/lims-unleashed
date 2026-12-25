<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import FileInput from '@/Components/base/FileInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { destinations, levelNotes, levels, revisionGuard } from '@/Support/documents.mjs'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

/** Every step of a document that needs something written down before it happens. */
const props = defineProps({
  kind: { type: String, required: true },
  document: { type: Object, required: true },
  today: { type: String, default: '' },
  task: { type: Object, default: null },
  copy: { type: Object, default: null },
  reminders: { type: Number, default: 0 },
  previous: { type: Object, default: null },
  recipients: { type: Array, default: () => [] },
  people: { type: Array, default: () => [] },
  folders: { type: Array, default: () => [] },
  others: { type: Array, default: () => [] },
  inUse: { type: Array, default: () => [] },
  // Takes the chosen folder when several documents move at once.
  handler: { type: Function, default: null },
})
const emit = defineEmits(['closed'])

const today = props.today || laboratoryDate(new Date())
const nextReview = shiftCalendarDay(today, 0, props.document.review_interval_months || 12)
const noun = props.document.type === 'folder' ? 'pasta' : props.handler ? 'documentos' : 'documento'
const approvers = computed(() => props.people.filter(person => person.approver))
const approver = [props.document.approver_id, props.document.created_by, props.document.operator_id].find(id => approvers.value.some(person => person.id === id)) ?? null
const round = props.document.state === 'in_review'
const issued = props.document.in_force?.revision_code
const kinds = {
  submit: { title: round ? 'Reiniciar revisão' : 'Enviar para revisão', save: round ? 'Reiniciar' : 'Enviar', route: 'files.submit-review', values: { reviewer_ids: [], approver_id: approver, due_date: shiftCalendarDay(today, 7), change_reason: round ? '' : props.document.change_reason || '' } },
  approve: { title: `Aprovar ${props.document.revision}`, save: 'Aprovar', route: 'files.approve', values: { effective_at: today, review_due_at: props.document.requires_periodic_review ? nextReview : '', change_reason: '' } },
  agree: { title: 'Parecer sobre a ' + props.document.revision, save: 'Dar parecer favorável', route: 'files.opinion', values: { task_id: props.task?.id, comment: '' } },
  distribute: { title: 'Distribuir ' + issued, save: 'Distribuir', route: 'files.distribute', values: { recipient_ids: [], due_on: shiftCalendarDay(today, 7), instructions: '' } },
  remind: { title: 'Lembrar leitura da ' + issued, save: 'Enviar lembrete', route: 'files.remind', values: { distribution_id: props.copy?.id ?? null } },
  withdraw: { title: 'Retirar cópia da ' + issued, save: 'Retirar cópia', route: 'files.withdraw', values: { distribution_id: props.copy?.id, change_reason: '' } },
  sendBack: { title: 'Devolver para correcção', save: 'Devolver', route: 'files.send-back', values: { task_id: props.task?.id ?? null, comment: '' } },
  reviewed: { title: 'Revisto sem alterações', save: 'Confirmar', route: 'files.reviewed', values: { review_due_at: nextReview, change_reason: '' } },
  revise: { title: 'Nova revisão', save: 'Carregar', route: 'files.revise', values: { file: null, change_reason: '' } },
  obsolete: { title: 'Tornar obsoleto', save: 'Tornar obsoleto', route: 'files.obsolete', values: { superseded_by: null, change_reason: '' } },
  share: { title: 'Dar acesso', save: 'Dar acesso', route: 'files.share', values: { user_id: null, access_level: 'read' } },
  move: { title: `Mover ${noun}`, save: 'Mover', route: 'files.move', method: 'put', values: { parent_id: props.document.parent_id, change_reason: '' } },
  rename: { title: `Mudar o nome ${noun === 'pasta' ? 'da pasta' : 'do documento'}`, save: 'Guardar', route: 'files.rename', method: 'put', values: { name: props.document.name, change_reason: '' } },
}
const step = kinds[props.kind]
const guard = props.document.version_id ? revisionGuard(props.document, ['reviewed', 'distribute', 'remind', 'withdraw'].includes(props.kind)) : {}
const form = useForm({ ...guard, ...step.values })
const reviewers = computed(() => props.people.filter(person => ![props.document.author_id, form.approver_id].includes(person.id)))
const general = computed(() => ['file_id', 'version_id', 'context_lab_id', 'control_revision', 'distribution_id', 'task_id', 'document_number',
  ...Object.keys(form.errors).filter(key => key.includes('.') || (key === 'file' && props.kind !== 'revise'))])
watch(() => form.approver_id, id => { form.reviewer_ids = form.reviewer_ids.filter(person => person !== id) })
watch(() => form.effective_at, day => {
  if (day && props.document.requires_periodic_review) form.review_due_at = shiftCalendarDay(day, 0, props.document.review_interval_months || 12)
})
const places = computed(() => destinations(props.folders, props.document.id))
const free = computed(() => props.people.filter(person => !props.inUse.some(access => access.id === person.id)))
const submit = () => props.handler ? props.handler(form.parent_id) : form[step.method ?? 'post'](route(step.route, props.document.id), { preserveScroll: true, forceFormData: props.kind === 'revise', onSuccess: () => emit('closed') })
</script>

<template>
  <FormPanel :form="form" :title="step.title" :save="step.save" :general="general" @submit="submit" @closed="emit('closed')">
    <template v-if="kind === 'submit'">
      <p class="text-sm text-[var(--pl-muted)]">{{ round ? 'Os pareceres anteriores ficam no histórico. A nova ronda substitui todos os pedidos pendentes.' : 'Cada revisor dá o seu parecer sobre a ' + document.revision + '. A aprovação fica disponível depois de todos concordarem.' }}</p>
      <RecordSelect v-model="form.approver_id" :records="approvers" label="Quem aprova" :error="form.errors.approver_id" />
      <div>
        <RecordSelect v-model="form.reviewer_ids" multiple :records="reviewers" label="Quem revê" placeholder="Escolher revisores" :error="form.errors.reviewer_ids" />
        <p class="mt-2 text-sm text-[var(--pl-muted)]">{{ reviewers.length ? 'Até 10 pessoas, excluindo o autor e quem aprova. O acesso para parecer termina com a resposta.' : 'Não há revisores elegíveis. É necessária uma pessoa diferente do autor e de quem aprova.' }}</p>
      </div>
      <BaseInput v-model="form.due_date" label="Responder até" type="date" required :min="today" :error="form.errors.due_date" />
      <BaseTextarea v-model="form.change_reason" :label="round ? 'Motivo da nova ronda' : 'O que mudou nesta revisão'" required :error="form.errors.change_reason" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'agree'">
      <p class="text-sm">Ao dar parecer favorável confirma que verificou o conteúdo da {{ document.revision }}. A decisão final cabe a {{ document.designated_approver || 'quem gere o documento' }}.</p>
      <BaseTextarea v-model="form.comment" label="O que verificou" required :error="form.errors.comment" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'distribute'">
      <p class="text-sm">Cada destinatário recebe a {{ issued }} em vigor e um pedido de confirmação de leitura. Esta entrega termina quando a revisão for substituída.</p>
      <div>
        <RecordSelect v-model="form.recipient_ids" multiple :records="recipients" label="Destinatários" placeholder="Escolher pessoas" :error="form.errors.recipient_ids" />
        <button v-if="previous?.ids.length && previous.ids.length <= 250" type="button" class="ds-link mt-2 mr-4 text-sm" @click="form.recipient_ids = [...previous.ids]">Usar destinatários da {{ previous.revision }} ({{ previous.ids.length }})</button>
        <button v-if="recipients.length > 1 && recipients.length <= 250" type="button" class="ds-link mt-2 text-sm" @click="form.recipient_ids = form.recipient_ids.length === recipients.length ? [] : recipients.map(person => person.id)">{{ form.recipient_ids.length === recipients.length ? 'Limpar selecção' : 'Seleccionar todos (' + recipients.length + ')' }}</button>
      </div>
      <BaseInput v-model="form.due_on" label="Confirmar leitura até" type="date" required :min="today" :error="form.errors.due_on" />
      <BaseTextarea v-model="form.instructions" label="Instruções para a equipa" :error="form.errors.instructions" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'remind'">
      <p class="text-sm">O lembrete será enviado a {{ copy?.name || (reminders === 1 ? 'uma pessoa' : reminders + ' pessoas') }}. Só recebem lembretes os destinatários que ainda não confirmaram e que hoje não foram lembrados.</p>
    </template>
    <template v-else-if="kind === 'withdraw'">
      <p class="text-sm">Retira a cópia atribuída a {{ copy?.name }}. A confirmação de leitura e os outros acessos mantêm-se.</p>
      <BaseTextarea v-model="form.change_reason" label="Motivo da retirada" :error="form.errors.change_reason" required maxlength="1000" />
    </template>
    <template v-else-if="kind === 'approve'">
      <BaseInput v-model="form.effective_at" label="Entra em vigor a" type="date" :min="today" required :error="form.errors.effective_at" />
      <BaseInput v-if="document.requires_periodic_review" v-model="form.review_due_at" label="Rever até" type="date" :min="shiftCalendarDay(form.effective_at || today, 1)" required :error="form.errors.review_due_at" />
      <BaseTextarea v-model="form.change_reason" label="Fundamento da aprovação" required :error="form.errors.change_reason" maxlength="1000" />
      <p v-if="document.in_force && document.in_force.revision_code !== document.revision" class="text-sm text-[var(--pl-muted)]">A {{ document.in_force.revision_code }} deixa de poder ser usada nessa data.</p>
    </template>
    <BaseTextarea v-else-if="kind === 'sendBack'" v-model="form.comment" label="O que tem de mudar" required :error="form.errors.comment" maxlength="1000" />
    <template v-else-if="kind === 'reviewed'">
      <p class="text-sm">Confirma que releu a {{ document.in_force?.revision_code }} e que continua correcta.</p>
      <BaseInput v-model="form.review_due_at" label="Próxima revisão" type="date" :min="shiftCalendarDay(today, 1)" required :error="form.errors.review_due_at" />
      <BaseTextarea v-model="form.change_reason" label="Por que se mantém a revisão" required :error="form.errors.change_reason" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'revise'">
      <div class="ds-field-group"><label for="revision-file" class="ds-field-label">Ficheiro</label><FileInput id="revision-file" class="mt-2" required :aria-invalid="Boolean(form.errors.file)" @change="form.file = $event.target.files[0] ?? null" /><p v-if="form.errors.file" class="ds-field-error" role="alert">{{ form.errors.file }}</p></div>
      <BaseTextarea v-model="form.change_reason" label="O que mudou" required :error="form.errors.change_reason" maxlength="1000" />
      <p class="text-sm text-[var(--pl-muted)]">Fica em rascunho.<template v-if="document.in_force"> A {{ document.in_force.revision_code }} continua em vigor até a nova ser aprovada.</template></p>
    </template>
    <template v-else-if="kind === 'obsolete'">
      <RecordSelect v-model="form.superseded_by" :records="others" label="Substituído por" placeholder="Nenhum documento" :error="form.errors.superseded_by" />
      <BaseTextarea v-model="form.change_reason" label="Porque deixa de ser usado" required :error="form.errors.change_reason" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'share'">
      <RecordSelect v-model="form.user_id" :records="free" label="Pessoa" :error="form.errors.user_id" />
      <fieldset class="pl-choices"><legend class="ds-field-label mb-2">O que pode fazer</legend><label v-for="(note, key) in levelNotes" :key="key" class="pl-choice"><RadioInput v-model="form.access_level" name="access_level" :value="key" /><span><strong>{{ levels[key] }}</strong><small>{{ note }}</small></span></label></fieldset>
    </template>
    <template v-else-if="kind === 'move'">
      <RecordSelect v-model="form.parent_id" :records="places" label="Pasta" placeholder="Biblioteca, sem pasta" :error="form.errors.parent_id" />
      <BaseInput v-if="!handler" v-model="form.change_reason" label="Motivo" :error="form.errors.change_reason" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'rename'">
      <BaseInput v-model="form.name" label="Nome" required maxlength="255" :error="form.errors.name" />
      <BaseInput v-model="form.change_reason" label="Motivo" :error="form.errors.change_reason" maxlength="1000" />
    </template>
  </FormPanel>
</template>
