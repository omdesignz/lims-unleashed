<script setup>
import { computed } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { LockKeyhole, Send } from '@lucide/vue'
import Combobox from '@/Components/combobox.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { shiftCalendarDay, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  rating: { type: Object, required: true }, operation: { type: String, required: true },
  team: { type: Array, required: true }, operatorId: { type: Number, required: true },
  dependency: { type: Object, required: true },
  today: { type: String, required: true }, nextWeek: { type: String, required: true },
})
const emit = defineEmits(['closed'])
const { rating, operation, dependency } = props
const [title, save] = {
  assign: ['Responsável e prazo', 'Guardar atribuição'],
  note: ['Nota interna', 'Guardar nota'],
  reply: ['Responder ao cliente', 'Publicar resposta'],
  close: ['Verificar o resultado', 'Verificar e encerrar'],
  link: ['Associar reclamação', 'Associar reclamação'],
  reopen: ['Reabrir seguimento', 'Reabrir seguimento'],
}[operation]
const privateLabel = {
  assign: 'Justificação da alteração', note: 'Observações internas', reply: 'O que investigou e que medidas tomou?',
  close: 'Como verificou se o problema ficou resolvido?', reopen: 'O que exige nova análise?', link: 'Porque se trata do mesmo assunto?',
}
const form = useForm({
  owner_id: rating.owner_id ?? props.operatorId, due_on: operation === 'assign' && rating.due_on >= props.today ? rating.due_on : props.nextWeek,
  message: '', contact_attempt: '', note: '', complaint: null,
})
function loadComplaints(term) {
  return new Promise((resolve, reject) => {
    router.get(route('ratings.show', rating.id), { term: term.trim().slice(0, 150) }, {
      only: ['candidates'], preserveScroll: true, preserveState: true, preserveUrl: true, replace: true,
      onSuccess: page => resolve((page.props.candidates || []).map(item => ({
        value: item.id, label: item.title, optionDetail: item.description, revision: item.revision,
      }))),
      onCancel: () => resolve([]), onError: () => reject(new Error()),
      onHttpException: () => { reject(new Error()); return false },
      onNetworkError: () => { reject(new Error()); return false },
    })
  })
}
const postpone = computed(() => operation === 'assign' && rating.due_on && form.due_on > rating.due_on)
const earliestDate = operation === 'reply' ? shiftCalendarDay(props.today, 1)
  : operation === 'assign' && rating.follow_up_status === 'waiting' && rating.due_on > props.today ? rating.due_on : props.today
const silent = operation === 'close' && rating.follow_up_status === 'waiting'
function submit() {
  if (form.processing) return
  if (operation === 'link' && !form.complaint) return form.setError('complaint_id', 'Seleccione a reclamação a associar.')
  if (operation === 'assign' && !form.owner_id) return form.setError('owner_id', 'Escolha o responsável pelo seguimento.')
  form.clearErrors()
  form.transform(data => ({
    operation, revision: rating.revision, note: data.note,
    ...(operation === 'assign' && { owner_id: data.owner_id }),
    ...(['assign', 'reply', 'reopen'].includes(operation) && { due_on: data.due_on }),
    ...(operation === 'reply' && { message: data.message }),
    ...(operation === 'link' && { complaint_id: data.complaint.value, complaint_revision: data.complaint.revision }),
    ...(operation === 'close' && { complaint_revision: dependency.revision }),
    ...(silent && { contact_attempt: data.contact_attempt }),
  })).post(route('ratings.work', rating.id), {
    preserveScroll: true, ...reviewErrors(form), onSuccess: () => emit('closed'),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="rating.reference + ' · ' + rating.subject"
    :general="['revision', 'request', 'operation', 'complaint_revision', ...(operation !== 'assign' ? ['owner_id'] : [])]" @submit="submit" @closed="emit('closed')">
    <RecordSelect v-if="operation === 'assign'" v-model="form.owner_id" :records="team" label="Responsável pelo seguimento" :error="form.errors.owner_id" />
    <template v-if="operation === 'link'">
      <Combobox v-model="form.complaint" title-label="Reclamação desta conta" placeholder="Pesquisar por referência ou assunto"
        :load-options="loadComplaints" no-results-text="Sem reclamações disponíveis." :has-error="!!form.errors.complaint_id" />
      <p v-if="form.errors.complaint_id" class="ds-field-error" role="alert">{{ form.errors.complaint_id }}</p>
      <p v-if="form.complaint" class="text-sm wrap-anywhere"><strong>{{ form.complaint.label }}</strong><br />{{ form.complaint.optionDetail }}</p>
      <p class="pl-banner text-sm">Confirme que os registos tratam do mesmo assunto. O cliente verá a ligação e continuará a conversa na reclamação. O seguimento só poderá terminar depois de a reclamação ser encerrada.</p>
    </template>
    <p v-if="operation === 'close' && !silent" class="pl-banner text-sm">{{ rating.linked ? 'Reclamação encerrada. Confirme se as medidas resolveram o problema comunicado.' : 'O cliente aceitou a resposta. Registe a evidência da verificação.' }}</p>
    <BaseTextarea v-if="silent" v-model="form.contact_attempt" label="Quando e como tentou contactar o cliente?" :rows="2" required maxlength="1500" :error="form.errors.contact_attempt" />
    <section v-if="operation !== 'assign' || rating.owner_id || postpone" class="grid gap-3">
      <p class="pl-k pl-muted inline-flex items-center gap-2"><LockKeyhole class="size-3.5" aria-hidden="true" />Apenas para o laboratório</p>
      <BaseTextarea v-model="form.note" :label="privateLabel[operation]" :rows="3" :required="operation !== 'assign' || Boolean(postpone)" maxlength="3000" :error="form.errors.note" />
    </section>
    <section v-if="operation === 'reply'" class="grid gap-3 border-t border-[var(--pl-line)] pt-5">
      <p class="pl-k pl-acc inline-flex items-center gap-2"><Send class="size-3.5" aria-hidden="true" />Visível no portal · {{ rating.recipient }}</p>
      <BaseTextarea v-model="form.message" label="Resposta ao cliente" placeholder="Explique a solução e peça ao cliente para confirmar o resultado." :rows="4" required maxlength="3000" :error="form.errors.message" />
    </section>
    <div v-if="['assign','reply','reopen'].includes(operation)" class="grid gap-2">
      <BaseInput v-model="form.due_on" :label="operation === 'reply' ? 'Voltar a contactar em' : 'Prazo de seguimento'" type="date" required
        :min="earliestDate" :error="form.errors.due_on" />
      <p v-if="operation === 'reply'" class="pl-muted text-sm">Se o cliente não confirmar, registe o contacto a partir desta data.</p>
      <p v-if="postpone" class="pl-muted text-sm">Prazo anterior · {{ formatDate(rating.due_on) }}. Justifique o adiamento.</p>
    </div>
  </FormPanel>
</template>
