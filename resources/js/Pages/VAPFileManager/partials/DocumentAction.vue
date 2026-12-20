<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import FileInput from '@/Components/base/FileInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { destinations, levelNotes, levels } from '@/Support/documents.mjs'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

/** Every step of a document that needs something written down before it happens. */
const props = defineProps({
  kind: { type: String, required: true },
  document: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  folders: { type: Array, default: () => [] },
  others: { type: Array, default: () => [] },
  inUse: { type: Array, default: () => [] },
  // Takes the chosen folder when several documents move at once.
  handler: { type: Function, default: null },
})
const emit = defineEmits(['closed'])

const today = laboratoryDate(new Date())
const nextReview = shiftCalendarDay(today, 0, props.document.review_interval_months || 12)
const noun = props.document.type === 'folder' ? 'pasta' : props.handler ? 'documentos' : 'documento'
const kinds = {
  submit: { title: 'Enviar para revisão', save: 'Enviar', route: 'files.submit-review', values: { assigned_to: null, due_date: '', change_reason: '' } },
  approve: { title: `Aprovar ${props.document.revision}`, save: 'Aprovar', route: 'files.approve', values: { effective_at: today, review_due_at: props.document.requires_periodic_review ? nextReview : '', change_reason: '' } },
  sendBack: { title: 'Devolver para correcção', save: 'Devolver', route: 'files.send-back', values: { comment: '' } },
  reviewed: { title: 'Revisto sem alterações', save: 'Confirmar', route: 'files.reviewed', values: { review_due_at: nextReview, change_reason: '' } },
  revise: { title: 'Nova revisão', save: 'Carregar', route: 'files.revise', values: { file: null, change_reason: '' } },
  obsolete: { title: 'Tornar obsoleto', save: 'Tornar obsoleto', route: 'files.obsolete', values: { superseded_by: null, change_reason: '' } },
  share: { title: 'Dar acesso', save: 'Dar acesso', route: 'files.share', values: { user_id: null, access_level: 'read' } },
  move: { title: `Mover ${noun}`, save: 'Mover', route: 'files.move', method: 'put', values: { parent_id: props.document.parent_id, change_reason: '' } },
  rename: { title: `Mudar o nome ${noun === 'pasta' ? 'da pasta' : 'do documento'}`, save: 'Guardar', route: 'files.rename', method: 'put', values: { name: props.document.name, change_reason: '' } },
}
const step = kinds[props.kind]
const form = useForm({ ...step.values })
const places = computed(() => destinations(props.folders, props.document.id))
const free = computed(() => props.people.filter(person => !props.inUse.some(access => access.id === person.id)))
const submit = () => props.handler ? props.handler(form.parent_id) : form[step.method ?? 'post'](route(step.route, props.document.id), { preserveScroll: true, forceFormData: props.kind === 'revise', onSuccess: () => emit('closed') })
</script>

<template>
  <FormPanel :form="form" :title="step.title" :save="step.save" :general="['file_id', kind === 'revise' ? 'none' : 'file', 'version_id']" @submit="submit" @closed="emit('closed')">
    <template v-if="kind === 'submit'">
      <RecordSelect v-model="form.assigned_to" :records="people" label="Quem revê" placeholder="Sem pessoa indicada" :error="form.errors.assigned_to" />
      <BaseInput v-model="form.due_date" label="Responder até" type="date" :min="today" :error="form.errors.due_date" />
      <BaseTextarea v-model="form.change_reason" label="O que mudou nesta revisão" required :error="form.errors.change_reason" maxlength="1000" />
    </template>
    <template v-else-if="kind === 'approve'">
      <BaseInput v-model="form.effective_at" label="Entra em vigor a" type="date" required :error="form.errors.effective_at" />
      <BaseInput v-if="document.requires_periodic_review" v-model="form.review_due_at" label="Rever até" type="date" :min="form.effective_at" :error="form.errors.review_due_at" />
      <BaseTextarea v-model="form.change_reason" label="Fundamento da aprovação" required :error="form.errors.change_reason" maxlength="1000" />
      <p v-if="document.in_force && document.in_force.revision_code !== document.revision" class="text-sm text-[var(--pl-muted)]">A {{ document.in_force.revision_code }} deixa de poder ser usada nessa data.</p>
    </template>
    <BaseTextarea v-else-if="kind === 'sendBack'" v-model="form.comment" label="O que tem de mudar" required :error="form.errors.comment" maxlength="1000" />
    <template v-else-if="kind === 'reviewed'">
      <p class="text-sm">Confirma que releu a {{ document.in_force?.revision_code }} e que continua correcta.</p>
      <BaseInput v-model="form.review_due_at" label="Próxima revisão" type="date" :min="shiftCalendarDay(today, 1)" required :error="form.errors.review_due_at" />
      <BaseTextarea v-model="form.change_reason" label="Observações" :error="form.errors.change_reason" maxlength="1000" />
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
