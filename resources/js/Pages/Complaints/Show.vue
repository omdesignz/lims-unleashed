<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Mail, TriangleAlert } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { complaintJourney, complaintSeverities, complaintStages, confidentiality, describeComplaintEntry, isUnanswered, nextMove } from '@/Support/complaints.mjs'
import { stageOf, stages } from '@/Support/nonConformity.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  complaint: { type: Object, required: true },
  // The agent it came from, when a person did not type it in.
  agent: { type: String, default: null },
  revision: { type: String, required: true },
  history: { type: Array, default: () => [] },
  nonConformities: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const canEdit = computed(() => hasPermission('edit_occurrences'))
const people = computed(() => props.team.map(({ id, name }) => ({ value: id, label: name })))
const initial = () => ({
  status: props.complaint.status,
  assigned_to_id: props.complaint.assigned_to_id,
  root_cause: props.complaint.root_cause ?? '',
  corrective_action: props.complaint.corrective_action ?? '',
  follow_up_notes: props.complaint.follow_up_notes ?? '',
  revision: props.revision,
})

const form = useForm(initial())
const owner = ref(null)
const selectOwner = () => { owner.value = props.complaint.assigned_to_id ? { value: props.complaint.assigned_to_id, label: props.complaint.owner ?? 'Responsável anterior' } : null }
selectOwner()
watch(owner, option => { form.assigned_to_id = option?.value ?? null })

const state = computed(() => complaintStages[props.complaint.status])
const move = computed(() => nextMove(props.complaint, form))
const unsaved = computed(() => ['assigned_to_id', 'root_cause', 'corrective_action', 'follow_up_notes'].some(field => (form[field] ?? '') !== (initial()[field] ?? '')))
const steps = computed(() => complaintJourney(props.complaint, props.history, value => formatDate(value, true)))
const entries = computed(() => props.history.map(describeComplaintEntry))

function save(status = props.complaint.status) {
  if (form.processing) return
  form.clearErrors()
  form.transform(data => ({ ...data, status })).put(route('complaints.update', props.complaint.id), {
    preserveScroll: true,
    onSuccess: () => {
      form.defaults(initial())
      form.reset()
      selectOwner()
    },
    onHttpException: () => { form.setError('request', 'Não foi possível guardar. Actualize a página e verifique a autorização.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. O que escreveu foi mantido; tente novamente.'); return false },
  })
}

const facts = computed(() => [
  ['Cliente', props.complaint.customer],
  ['Armazém', props.complaint.warehouse],
  ['Quem reclamou', props.complaint.reported_by_name],
  ['Recebida', formatDate(props.complaint.received_at, true)],
  ['Registada por', props.agent && `Agente ${props.agent}`],
  [isUnanswered(props.complaint) ? 'À espera' : 'Respondida em', counted(props.complaint.age_days, 'dia')],
  ['Acesso', confidentiality[props.complaint.confidentiality_level]],
].filter(([, value]) => value))

const answerLink = computed(() => props.complaint.reported_by_email
  ? `mailto:${encodeURIComponent(props.complaint.reported_by_email)}?subject=${encodeURIComponent(`Reclamação ${props.complaint.reference}: ${props.complaint.title}`)}`
  : null)
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="complaint.reference" />
    <PageHeader :trail="[{ title: 'Reclamações', url: route('complaints.index') }, { title: complaint.reference }]" :title="complaint.title">
      <template #badges>
        <StatusChip :tone="state?.tone">{{ state?.label }}</StatusChip>
        <StatusChip :tone="complaintSeverities[complaint.severity]?.tone">{{ complaintSeverities[complaint.severity]?.label }}</StatusChip>
      </template>
      <template #actions>
        <a v-if="answerLink" :href="answerLink" class="ds-button ds-button-secondary"><Mail aria-hidden="true" /> Escrever ao cliente</a>
        <Link v-if="hasPermission('add_occurrences')" :href="route('vap_non_conformities.create', { complaint: complaint.id })" class="ds-button ds-button-secondary"><TriangleAlert aria-hidden="true" /> Abrir não conformidade</Link>
      </template>
    </PageHeader>

    <Journey :steps="steps" label="Percurso da reclamação" />

    <p v-if="complaint.is_late" role="status" class="pl-banner pl-banner-bad text-sm"><span>A recepção está por confirmar há {{ counted(complaint.age_days, 'dia') }}. O cliente ainda não sabe que o laboratório tomou conta do caso.</span></p>

    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="complaint-text">
          <div class="pl-panel-head"><h2 id="complaint-text" class="font-semibold">O que o cliente disse</h2></div>
          <p class="max-w-prose whitespace-pre-wrap p-4 leading-7 sm:p-6">{{ complaint.description }}</p>
        </section>

        <form class="pl-panel" aria-labelledby="complaint-treatment" :aria-busy="form.processing" @submit.prevent="save()">
          <div class="pl-panel-head"><h2 id="complaint-treatment" class="font-semibold">Tratamento</h2></div>
          <fieldset class="grid min-w-0 gap-6 p-4 sm:p-6" :disabled="!canEdit || complaint.status === 'closed'">
            <legend class="sr-only">Causa, resposta e responsável</legend>
            <p v-if="form.errors.request || form.errors.revision" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.request || form.errors.revision }}</p>
            <div class="ds-field-group max-w-md">
              <Combobox v-model="owner" title-label="Responsável" :options="people" :disable-input="!canEdit || complaint.status === 'closed'" :has-error="Boolean(form.errors.assigned_to_id)" placeholder="Pesquisar no laboratório" />
              <p v-if="form.errors.assigned_to_id" class="ds-field-error" role="alert">{{ form.errors.assigned_to_id }}</p>
            </div>
            <BaseTextarea v-model="form.root_cause" label="Porque aconteceu" hint="A causa apurada, não a descrição do problema." :error="form.errors.root_cause" :rows="4" maxlength="10000" />
            <BaseTextarea v-model="form.corrective_action" label="O que foi feito" hint="A resposta dada ao cliente e o que muda para não se repetir." :error="form.errors.corrective_action" :rows="4" maxlength="10000" />
            <BaseTextarea v-model="form.follow_up_notes" label="Notas internas" :error="form.errors.follow_up_notes" :rows="3" maxlength="10000" />
            <div v-if="canEdit && complaint.status !== 'closed'"><button type="submit" class="ds-button ds-button-secondary" :disabled="form.processing || !unsaved">Guardar sem avançar</button></div>
          </fieldset>
        </form>
      </div>

      <aside class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="complaint-facts">
          <div class="pl-panel-head"><h2 id="complaint-facts" class="font-semibold">Dados</h2></div>
          <dl class="pl-facts">
            <div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
            <div v-if="complaint.reported_by_email" class="pl-fact"><dt>E-mail</dt><dd class="break-all">{{ complaint.reported_by_email }}</dd></div>
          </dl>
        </section>

        <section v-if="nonConformities.length" class="pl-panel" aria-labelledby="complaint-nc">
          <div class="pl-panel-head"><h2 id="complaint-nc" class="font-semibold">Não conformidades ligadas</h2></div>
          <ul>
            <li v-for="record in nonConformities" :key="record.id" class="grid gap-1 border-b border-[var(--pl-line)] px-4 py-3 text-sm last:border-b-0">
              <Link :href="route('vap_non_conformities.show', record.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ record.title }}</Link>
              <span class="flex items-center justify-between gap-3 text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ record.nc_number }}</span><StatusChip :tone="stages[stageOf(record)]?.tone">{{ stages[stageOf(record)]?.label }}</StatusChip></span>
            </li>
          </ul>
        </section>

        <section class="pl-panel" aria-labelledby="complaint-history">
          <div class="pl-panel-head"><h2 id="complaint-history" class="font-semibold">Histórico</h2></div>
          <ol v-if="entries.length" class="pl-history">
            <li v-for="entry in entries" :key="entry.id" :data-tone="entry.tone">
              <h3>{{ entry.title }}</h3>
              <p class="text-xs text-[var(--pl-muted)]">{{ entry.actor || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p>
              <p v-if="entry.detail" class="mt-1 text-sm">{{ entry.detail }}</p>
            </li>
          </ol>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem alterações registadas.</p>
        </section>
      </aside>
    </div>

    <NextStepBar v-if="canEdit" :label="move ? 'Próximo passo' : 'Concluída'">
      {{ move ? move.text : 'Esta reclamação está encerrada. Reabra-a se o cliente voltar a contactar.' }}
      <template #actions>
        <button v-if="!isUnanswered(complaint)" type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="save('in_review')">Reabrir</button>
        <button v-if="move" type="button" class="ds-button ds-button-primary" :disabled="form.processing || move.missing.length > 0" @click="save(move.to)">{{ form.processing ? 'A guardar…' : move.action }}</button>
      </template>
    </NextStepBar>
  </div>
</template>
