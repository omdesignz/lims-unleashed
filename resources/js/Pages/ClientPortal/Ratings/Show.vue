<script setup>
import { computed, nextTick, ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ArrowLeft, ArrowRight, Check, MessageSquareText, ShieldAlert } from '@lucide/vue'
import RatingAnswers from '@/Components/RatingAnswers.vue'
import ComplaintFiles from '@/Components/customer-requests/ComplaintFiles.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'
import { useComplaintFiles } from '@/Composables/useComplaintFiles'
import { complaintCategories } from '@/Support/complaints.mjs'
import { complaintTitle, customerStages, operations } from '@/Support/satisfaction.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: PortalLayout })
const props = defineProps({ rating: { type: Object, required: true }, contact: { type: String, default: '' } })
const stage = computed(() => customerStages[props.rating.status])
const waiting = computed(() => props.rating.status === 'waiting')
const field = ref(null)
const titles = {
  accept: ['Comentário sobre a solução (opcional)', 'Confirmar aceitação'],
  request: ['O que gostaria que o laboratório analisasse?', 'Enviar pedido de seguimento'],
  complaint: ['O que aconteceu?', 'Apresentar reclamação'],
}
const mode = ref('')
const draft = new Map()
const form = useForm({ body: '', title: '', contact: props.contact || '', complaint_category: 'service', expected_outcome: '', attachment_files: [] })
const { fileError } = useComplaintFiles(form)
const revision = ref('')
function choose(key) {
  if (form.processing) return
  if (mode.value) draft.set(mode.value, form.data())
  form.reset()
  form.clearErrors()
  mode.value = key
  revision.value = props.rating.revision
  if (!key) return
  if (draft.has(key)) Object.assign(form, draft.get(key))
  else if (key === 'complaint') {
    form.body = props.rating.review || ''
    form.title = complaintTitle(props.rating)
  }
  nextTick(() => field.value?.querySelector('input, textarea')?.focus())
}
function submit() {
  if (form.processing || !mode.value || fileError.value) return
  const operation = mode.value
  form.transform(data => ({
    operation, revision: revision.value, ...(operation === 'complaint' ? data : { body: data.body }),
  })).post(route('portal.ratings.respond', props.rating.id), {
    preserveScroll: operation !== 'complaint',
    onSuccess: () => { draft.clear(); mode.value = ''; form.reset() },
    onHttpException: () => { form.setError('request', 'Confirme se esta avaliação continua disponível.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. O texto foi mantido.'); return false },
  })
}
</script>

<template>
  <div class="pl-page min-w-0 space-y-5 max-sm:px-0! max-sm:pt-0! wrap-anywhere">
    <Head :title="rating.reference + ' · Avaliação'" />
    <PageHeader :title="rating.laboratory" :lede="rating.reference + ' · ' + rating.subject + ' · ' + formatDate(rating.created_at, true)">
      <template #badges><StatusChip :tone="stage[1]">{{ stage[0] }}</StatusChip></template>
      <template #actions>
        <Link :href="route('portal.ratings.index')" class="ds-button ds-button-secondary"><ArrowLeft aria-hidden="true" /> Avaliações</Link>
        <Link v-if="rating.request_url" :href="rating.request_url" class="ds-link inline-flex min-h-11 items-center gap-2 text-sm">Consultar o pedido avaliado <ArrowRight class="size-4" aria-hidden="true" /></Link>
      </template>
    </PageHeader>

    <div class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
      <section class="pl-panel min-w-0" aria-labelledby="feedback-history">
        <header class="pl-panel-head"><h2 id="feedback-history" class="font-semibold">Seguimento</h2></header>
        <ol v-if="rating.events.length" class="divide-y divide-[var(--pl-line)] px-5">
          <li v-for="(event, i) in rating.events" :key="i" class="py-4 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <strong>{{ operations[event.operation] }}</strong><time class="pl-muted text-xs">{{ formatDate(event.at, true) }}</time>
            </div>
            <p v-if="event.message" class="mt-2 whitespace-pre-wrap leading-6">{{ event.message }}</p>
          </li>
        </ol>
        <div class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] p-5 text-sm">
          <p v-if="!rating.linked || rating.complaint && rating.status !== 'closed'" class="leading-6">{{ stage[2] }}</p>
          <p v-if="waiting && rating.follow_up_on" class="pl-muted">Se não responder, o laboratório poderá voltar a contactar a partir de {{ formatDate(rating.follow_up_on) }}.</p>
          <Link v-if="rating.complaint" :href="rating.complaint.url" class="ds-link flex items-center justify-between gap-3">
            <span>Ver reclamação {{ rating.complaint.reference }} · {{ rating.complaint.title }}</span><ArrowRight class="size-4 shrink-0" aria-hidden="true" />
          </Link>
          <p v-else-if="rating.linked" role="status">Já existe uma reclamação associada. Contacte o laboratório com a referência {{ rating.reference }} para consultar o seguimento.</p>
          <template v-else-if="!mode">
            <div class="flex flex-wrap gap-2">
              <button v-if="waiting" type="button" class="ds-button ds-button-primary" @click="choose('accept')"><Check aria-hidden="true" />Aceitar resposta</button>
              <button type="button" class="ds-button ds-button-secondary" @click="choose('request')">
                <MessageSquareText aria-hidden="true" />{{ ['closed', 'accepted', 'waiting'].includes(rating.status) ? 'Pedir nova análise' : 'Pedir seguimento' }}
              </button>
            </div>
            <button type="button" class="ds-link inline-flex items-center gap-2 justify-self-start py-2" @click="choose('complaint')"><ShieldAlert class="size-4" aria-hidden="true" />Apresentar reclamação</button>
          </template>
          <form v-else ref="field" class="grid min-w-0 gap-4" :aria-busy="form.processing" @submit.prevent="submit">
            <template v-if="mode === 'complaint'">
              <div v-if="rating.existing_complaints?.length" class="pl-banner grid gap-2">
                <strong>Já há uma reclamação sobre este pedido.</strong>
                <p>Se o assunto é o mesmo, continue a conversa existente. Para outra questão, preencha os dados abaixo.</p>
                <Link v-for="item in rating.existing_complaints" :key="item.reference" :href="item.url" class="ds-link">
                  {{ item.reference }} · {{ item.title }} <ArrowRight class="inline size-4" aria-hidden="true" />
                </Link>
              </div>
              <p v-else class="pl-banner">Vai abrir uma reclamação formal em {{ rating.laboratory }}, ligada a esta avaliação. Reveja os dados antes de enviar.</p>
              <BaseInput v-model="form.title" label="Assunto" maxlength="255" required :error="form.errors.title" />
              <BaseSelect v-model="form.complaint_category" label="Tipo de reclamação" required :error="form.errors.complaint_category">
                <option v-for="(label, value) in complaintCategories" :key="value" :value="value">{{ label }}</option>
              </BaseSelect>
            </template>
            <BaseTextarea v-model="form.body" :label="titles[mode][0]" :rows="3" maxlength="3000" :required="mode !== 'accept'" :error="form.errors.body" />
            <template v-if="mode === 'complaint'">
              <BaseTextarea v-model="form.expected_outcome" label="Solução pretendida (opcional)" :rows="2" maxlength="2000" :error="form.errors.expected_outcome" />
              <BaseInput v-model="form.contact" type="tel" label="Telefone de contacto" maxlength="255" required :error="form.errors.contact" />
              <ComplaintFiles :form="form" />
            </template>
            <div v-if="form.hasErrors" role="alert" class="ds-field-error">
              <p>{{ Object.values(form.errors)[0] }}</p>
              <button v-if="form.errors.revision" type="button" class="ds-link mt-2" @click="choose('')">Rever a actualização antes de responder</button>
            </div>
            <div class="flex flex-wrap justify-end gap-2">
              <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="choose('')">Voltar</button>
              <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || Boolean(fileError)">{{ form.processing ? 'A enviar…' : titles[mode][1] }}</button>
            </div>
          </form>
        </div>
      </section>
      <RatingAnswers :rating="rating" />
    </div>
  </div>
</template>
