<script setup>
import { useForm } from '@inertiajs/vue3'
import { computed, nextTick, ref } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { formatDate } from '@/Utils/presentation.mjs'

/**
 * The signed stages of the dossier. Each one asks for its evidence and leaves who,
 * when and why in the history. The page's next-step bar opens a stage through `choose`.
 */
const props = defineProps({
  record: { type: Object, required: true },
  can: { type: Object, default: () => ({}) },
  // With two steps, the effectiveness verification also closes the dossier.
  closureSteps: { type: Number, default: 3 },
})
const verificationCloses = computed(() => props.closureSteps === 2)
const selected = ref('')
const panel = ref(null)
const form = useForm({ request_id: '', workflow_revision: props.record.workflow_revision, evidence: '' })
const labels = computed(() => ({
  resolve: 'Registar resolução',
  verify: verificationCloses.value ? 'Verificar e encerrar' : 'Verificar resolução',
  close: 'Encerrar dossier',
  reopen: 'Reabrir dossier',
  edited: 'Edição registada',
  verification_invalidated: 'Verificação invalidada',
}))
/** The history names what happened then: a verification that closed the dossier says so. */
function historyLabel(entry) {
  if (entry.action === 'verify') return entry.to === 'closed' ? 'Verificar e encerrar' : 'Verificar resolução'
  return labels.value[entry.action] ?? entry.action
}
const flowTitle = computed(() => verificationCloses.value ? 'Resolução → Verificação e encerramento' : 'Resolução → Verificação → Encerramento')
const questions = computed(() => ({
  resolve: { label: 'O que foi feito e com que resultado', hint: 'Descreva a solução aplicada e a evidência de que o desvio foi corrigido.' },
  verify: {
    label: 'Como foi confirmada a eficácia',
    hint: verificationCloses.value
      ? 'Confirme a eficácia da resolução. Este laboratório encerra o dossier com esta verificação.'
      : 'Confirme que a causa foi eliminada e que o desvio não voltou a acontecer. Depois desta etapa o dossier pode ser encerrado.',
  },
  close: { label: 'Observação de encerramento (opcional)', hint: 'Depois de encerrado, o dossier só aceita observações.' },
  reopen: { label: 'Motivo da reabertura', hint: 'O ciclo anterior fica guardado no histórico e o dossier volta a tratamento.' },
}))
const choices = computed(() => {
  if (props.record.deleted_at) return []
  const status = props.record.status
  return [
    ...(['opened', 'in_progress'].includes(status) ? ['resolve'] : []),
    ...(status === 'resolved' && props.record.resolution_evidence && !props.record.verified_at ? ['verify'] : []),
    ...(status === 'resolved' && props.record.verified_at && props.record.verification_evidence ? ['close'] : []),
    ...(['resolved', 'closed'].includes(status) ? ['reopen'] : []),
  ].filter(action => props.can[action])
})
const history = computed(() => [...(props.record.workflow_history ?? [])].reverse())

async function choose(action) {
  selected.value = action
  form.clearErrors()
  form.evidence = ''
  form.request_id = crypto.randomUUID()
  form.workflow_revision = props.record.workflow_revision
  await nextTick()
  panel.value?.querySelector('textarea')?.focus()
}
function submit() {
  if (form.processing || !selected.value) return
  form.post(route('vap_non_conformities.transition', [props.record.id, selected.value]), {
    preserveScroll: true,
    onSuccess: () => { selected.value = ''; form.reset('evidence') },
    onHttpException: response => {
      form.setError('request', response.status === 409 ? 'O dossier mudou. Actualize a página antes de continuar; copie a evidência se necessário.' : 'Não foi possível registar a etapa. Evidência preservada.')
      return false
    },
    onNetworkError: () => { form.setError('request', 'Ligação interrompida. Pode repetir: a mesma operação não será registada duas vezes.'); return false },
    onCancel: () => form.setError('request', 'Pedido cancelado. Evidência preservada.'),
  })
}

defineExpose({ choose, choices, labels })
</script>

<template>
  <section ref="panel" class="pl-panel" aria-labelledby="lifecycle-heading">
    <div class="pl-panel-head h-auto min-h-[56px] flex-wrap py-2">
      <h2 id="lifecycle-heading" class="font-semibold">{{ flowTitle }}</h2>
      <div v-if="choices.length" class="flex flex-wrap gap-2">
        <button v-for="action in choices" :key="action" type="button" class="ds-button" :class="action === 'reopen' ? 'ds-button-ghost' : 'ds-button-secondary'" :disabled="form.processing" :aria-pressed="selected === action" @click="choose(action)">{{ labels[action] }}</button>
      </div>
    </div>

    <form v-if="selected" class="space-y-4 border-b border-[var(--pl-line)] bg-[var(--pl-layer)] p-4" @submit.prevent="submit">
      <BaseTextarea id="transition-evidence" v-model="form.evidence" :label="questions[selected].label" :hint="questions[selected].hint" :rows="4" maxlength="20000"
        :required="selected !== 'close'" :disabled="form.processing" :aria-invalid="!!form.errors.evidence" aria-describedby="transition-errors" />
      <div id="transition-errors" role="alert" class="ds-field-error"><p v-for="(error, key) in form.errors" :key="key">{{ error }}</p></div>
      <div class="flex flex-wrap gap-2">
        <button class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A registar…' : `Confirmar: ${labels[selected].toLowerCase()}` }}</button>
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="selected = ''">Cancelar</button>
      </div>
    </form>

    <p v-if="record.status === 'resolved' && !record.resolution_evidence" class="border-b border-[var(--pl-line)] p-4 text-sm">Este registo não tem evidência de resolução no novo fluxo. Reabra para iniciar um ciclo documentado.</p>

    <dl v-if="record.resolution_evidence || record.verification_evidence">
      <div v-if="record.resolution_evidence" class="pl-prose-row"><dt>Resolução<span class="block text-xs font-normal text-[var(--pl-muted)]">{{ formatDate(record.resolved_at, true) }}</span></dt><dd>{{ record.resolution_evidence }}</dd></div>
      <div v-if="record.verification_evidence" class="pl-prose-row"><dt>Verificação da eficácia<span class="block text-xs font-normal text-[var(--pl-muted)]">{{ formatDate(record.verified_at, true) }}</span></dt><dd>{{ record.verification_evidence }}</dd></div>
    </dl>
    <p v-else-if="!selected && !history.length" class="p-4 text-sm text-[var(--pl-muted)]">Cada etapa regista responsável, data e evidência. Alterações ao dossier resolvido exigem nova verificação.</p>

    <details v-if="history.length" class="border-t border-[var(--pl-line)] px-4" :open="history.length <= 4 || undefined">
      <summary class="flex min-h-12 cursor-pointer items-center text-sm font-semibold">Histórico do fluxo · {{ history.length }}</summary>
      <ol class="space-y-4 pb-5">
        <li v-for="entry in history" :key="entry.revision" class="border-l-2 border-[var(--pl-line-strong)] pl-4">
          <p class="text-sm font-semibold">{{ historyLabel(entry) }}</p>
          <p class="text-xs text-[var(--pl-muted)]">{{ entry.actor_name }} · {{ formatDate(entry.at, true) }} · revisão {{ entry.revision }}</p>
          <p v-if="entry.evidence" class="mt-1 max-w-[72ch] whitespace-pre-line text-sm">{{ entry.evidence }}</p>
        </li>
      </ol>
    </details>
  </section>
</template>
