<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Check, Send } from '@lucide/vue'
import ComplaintFiles from './ComplaintFiles.vue'
import { useComplaintFiles } from '@/Composables/useComplaintFiles'

const props = defineProps({ ticket: { type: Object, required: true }, unread: { type: Array, required: true } })
const emit = defineEmits(['busy'])
const item = computed(() => props.ticket.complaint)
const decision = computed(() => ['resolved', 'closed'].includes(item.value.status))
const canAccept = computed(() => item.value.status === 'resolved' && item.value.feedback !== 'accepted')
const form = useForm({ body: '', attachment_files: [] })
const { fileError } = useComplaintFiles(form)
const mode = ref('')
const drafts = new Map()
const input = ref(null)
const opened = ref(item.value.revision)
const started = computed(() => !!mode.value || Boolean(form.body || form.attachment_files.length))
const stale = computed(() => opened.value !== item.value.revision && started.value)
const operation = computed(() => mode.value || 'comment')
const labels = {
  comment: ['Mensagem para o laboratório', 'Enviar mensagem'],
  accept: ['Comentário sobre a solução (opcional)', 'Confirmar aceitação'],
  dispute: ['O que ficou por resolver?', 'Enviar pedido de nova análise'],
}
watch(() => form.processing, value => emit('busy', value))
watch(() => item.value.revision, current => {
  if (!started.value) opened.value = current
})
function choose(key) {
  const previous = operation.value
  mode.value = key
  if (previous !== operation.value) {
    drafts.set(previous, form.data())
    const restored = drafts.get(operation.value)
    form.body = restored?.body || ''
    form.attachment_files = restored?.attachment_files || []
  }
  form.clearErrors()
  nextTick(() => input.value?.focus({ preventScroll: true }))
}
function review() {
  opened.value = item.value.revision
  choose('')
}
function submit() {
  if (stale.value || form.processing || (decision.value && !mode.value) || fileError.value) return
  const revision = opened.value
  form.transform(data => ({ ...data, operation: operation.value, revision, seen: props.unread }))
    .post(route('portal.requests.complaint', props.ticket.id), {
      preserveScroll: true,
      onSuccess: () => { drafts.clear(); form.reset(); review() },
      onHttpException: () => { form.setError('request', 'Não foi possível enviar. Confirme o acesso à conversa.'); return false },
      onNetworkError: () => { form.setError('request', 'Falha de ligação. A mensagem foi mantida.'); return false },
    })
}
</script>

<template>
  <section id="complaint-reply" class="grid min-w-0 scroll-mt-24 gap-4 border-t border-[var(--pl-line)] p-4 text-sm sm:p-6">
    <p v-if="form.recentlySuccessful" role="status" class="pl-acc">Resposta registada na conversa.</p>
    <div v-if="stale" class="pl-banner flex flex-wrap items-center justify-between gap-3" role="alert">
      <span>A conversa mudou. Leia a nova informação antes de responder.</span>
      <button type="button" class="ds-link" @click="review">Já li a actualização</button>
    </div>
    <template v-else-if="decision && !mode">
      <strong v-if="canAccept">O assunto ficou resolvido?</strong>
      <p v-else-if="item.status === 'closed'">O laboratório encerrou a reclamação. Se ainda precisar de ajuda, peça uma nova análise.</p>
      <p v-else>Resposta aceite. O laboratório vai concluir o seguimento.</p>
      <div class="flex flex-wrap gap-2">
        <button v-if="canAccept" type="button" class="ds-button ds-button-primary" @click="choose('accept')"><Check aria-hidden="true" />Aceitar resposta</button>
        <button type="button" class="ds-button ds-button-secondary" @click="choose('dispute')">Pedir nova análise</button>
      </div>
    </template>
    <form v-else class="grid min-w-0 gap-3" :aria-busy="form.processing" @submit.prevent="submit">
      <p v-if="mode === 'accept'">A confirmação informa o laboratório de que a solução foi satisfatória.</p>
      <p v-if="mode === 'dispute'">A equipa vai reabrir a mesma reclamação. A conversa e os documentos são mantidos.</p>
      <label class="ds-field-group">
        <span class="ds-field-label">{{ labels[operation][0] }}</span>
        <textarea ref="input" v-model="form.body" class="ds-field min-h-24 resize-y" rows="3" maxlength="3000"
          :required="mode !== 'accept'" :disabled="form.processing" :aria-invalid="Boolean(form.errors.body)" />
      </label>
      <ComplaintFiles v-if="mode !== 'accept' || form.attachment_files.length" :form="form" />
      <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors)[0] }}</p>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <button v-if="mode" type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="choose('')">Voltar</button>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || Boolean(fileError) || (mode !== 'accept' && !form.body.trim())">
          <Send aria-hidden="true" />{{ form.processing ? 'A enviar…' : labels[operation][1] }}
        </button>
      </div>
    </form>
  </section>
</template>
