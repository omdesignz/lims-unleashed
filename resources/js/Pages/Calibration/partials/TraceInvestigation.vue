<script setup>
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { ShieldAlert } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import SlideOver from '@/Components/slide-over.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import TraceImpact from './TraceImpact.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  certificate: { type: Object, required: true },
  can: { type: Object, required: true },
  lab: { type: Number, required: true },
  today: { type: String, required: true },
  people: { type: Array, required: true },
})
const current = computed(() => props.certificate.issues.find(item => !item.verified_at))
const past = computed(() => props.certificate.issues.filter(item => item.verified_at))
const reporting = computed(() => !current.value && ['approved', 'legacy'].includes(props.certificate.decision) && (props.can.manage || props.can.approve))
const titles = {
  alert: 'Sinalizar problema', assign: 'Alterar responsável ou prazo', assess: 'Avaliar impacto',
  verify: 'Verificar tratamento', return: 'Devolver para reavaliação', link: 'Associar não conformidade',
}
const decisions = { withdraw: 'Retirar o certificado', reinstate: 'Manter o certificado' }
const selected = ref(null)
const op = ref(null)
const form = useForm({
  context_lab_id: props.lab, revision: '', operation: '', owner_id: null, due_on: '', reason: '',
  assessment: '', disposition: '', verification: '', non_conformity_id: null, case_revision: null,
})
function open(action) {
  form.reset()
  form.clearErrors()
  form.operation = action
  form.revision = current.value?.revision ?? props.certificate.revision
  form.owner_id = current.value?.owner_id ?? (props.people.length === 1 ? props.people[0].id : null)
  form.due_on = current.value?.due_on ?? ''
  form.assessment = current.value?.assessment ?? ''
  form.disposition = current.value?.disposition ?? ''
  selected.value = null
  op.value = action
}
async function cases(query) {
  const response = await fetch(route('calibration.trace.cases', { q: query }), { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('Não foi possível consultar os dossiers.')
  return response.json()
}
function submit() {
  const url = op.value === 'alert' ? route('calibration.trace.alert', props.certificate.id) : route('calibration.trace.work', current.value.id)
  form.non_conformity_id = selected.value?.value
  form.case_revision = selected.value?.revision
  form.post(url, { preserveScroll: true, onSuccess: () => { op.value = null } })
}
</script>

<template>
  <div v-if="reporting || current || past.length" class="grid min-w-0 gap-4">
    <section v-if="current" class="pl-panel" aria-labelledby="trace-investigation">
      <div class="pl-panel-head flex-wrap">
        <h2 id="trace-investigation" class="font-semibold">{{ current.reference }} · Investigação</h2>
        <StatusChip tone="bad">{{ current.state_label }}</StatusChip>
      </div>
      <div class="grid min-w-0 gap-4 p-4 text-sm wrap-anywhere">
        <p>{{ current.reason }}</p>
        <p class="pl-muted">{{ current.owner || 'Por atribuir' }} · <span :class="current.due_on && current.due_on < today ? 'text-[var(--pl-bad)]' : ''">{{ current.due_on ? 'Até ' + formatDate(current.due_on) : 'Prazo por definir' }}</span></p>
        <TraceImpact :issue="current" />
        <div v-if="current.assessment" class="grid gap-1">
          <strong>{{ decisions[current.disposition] }}</strong><p class="whitespace-pre-wrap">{{ current.assessment }}</p>
        </div>
        <p v-if="current.events.at(-1)?.operation === 'return'" class="pl-banner pl-banner-warn">Devolvido · {{ current.events.at(-1).note }}</p>
        <Link v-if="current.case" class="ds-link" :href="current.case.url">{{ current.case.number }} · {{ current.case.verified ? 'Eficácia verificada' : 'Acompanhar acções correctivas' }}</Link>
        <p v-else-if="current.linked" class="pl-muted">Não conformidade associada.</p>
        <div v-else-if="can.manage && (can.linkCase || can.createCase)" class="flex flex-wrap gap-3">
          <Link v-if="can.createCase" class="ds-link" :href="route('vap_non_conformities.create', { calibration_trace: current.id })">Abrir não conformidade</Link>
          <button v-if="can.linkCase" type="button" class="ds-link" @click="open('link')">Associar existente</button>
        </div>
        <p v-if="current.disposition === 'withdraw' && current.state === 'verification'" class="pl-banner pl-banner-warn">Antes de retirar, associe a não conformidade e corrija ou anule os certificados emitidos afectados.</p>
        <div class="flex flex-wrap items-center gap-2">
          <button v-if="can.manage && current.state === 'open'" type="button" class="ds-button ds-button-primary" @click="open('assess')">Avaliar impacto</button>
          <template v-if="can.approve && current.state === 'verification'">
            <p v-if="current.otherReviewer" class="pl-muted">Outra pessoa autorizada deve verificar esta avaliação.</p>
            <template v-else>
              <button type="button" class="ds-button ds-button-primary" @click="open('verify')">Verificar tratamento</button>
              <button type="button" class="ds-button ds-button-secondary" @click="open('return')">Devolver</button>
            </template>
          </template>
          <button v-if="can.manage" type="button" class="ds-button ds-button-ghost" @click="open('assign')">Responsável e prazo</button>
        </div>
      </div>
    </section>
    <div v-if="reporting" class="flex flex-wrap items-center justify-between gap-3 px-1 text-sm">
      <p class="max-w-sm pl-muted">Se a validade estiver em dúvida, suspenda a utilização e avalie o impacto nos trabalhos anteriores.</p>
      <button type="button" class="ds-button ds-button-secondary" @click="open('alert')"><ShieldAlert aria-hidden="true" /> Sinalizar problema</button>
    </div>
    <details v-for="issue in certificate.issues" :key="issue.id" class="pl-panel min-w-0 p-4 text-sm wrap-anywhere">
      <summary class="cursor-pointer font-medium">{{ issue.reference }} · {{ issue.verified_at ? decisions[issue.disposition] + ' · ' + formatDate(issue.verified_at) : 'Histórico da investigação' }}</summary>
      <TraceImpact v-if="issue.verified_at" :issue="issue" class="mt-4" />
      <Link v-if="issue.case" :href="issue.case.url" class="ds-link mt-3 inline-block">{{ issue.case.number }} · {{ issue.case.verified ? 'Eficácia verificada' : 'Acompanhar acções correctivas' }}</Link>
      <ol class="mt-4 grid gap-3">
        <li v-for="(event, index) in issue.events" :key="index">
          <strong>{{ event.title }}<template v-if="event.operation === 'assess'"> · {{ decisions[event.disposition] }}</template></strong><p class="whitespace-pre-wrap">{{ event.note }}</p>
          <p class="mt-1 text-xs pl-muted">{{ formatDate(event.at, true) }} · {{ event.by }}</p>
        </li>
      </ol>
    </details>
    <SlideOver v-if="op" size="narrow" :title="titles[op]" :description="certificate.number" :disabled="form.processing" @closed="op = null">
      <template #content>
        <form id="trace-work" class="grid gap-5 p-5 sm:p-7" @submit.prevent="submit">
          <p v-if="op === 'alert'" class="pl-banner pl-banner-warn text-sm">Esta acção suspende a referência e a entrega dos certificados dependentes. Os equipamentos e lotes de CQ afectados passam a exigir avaliação.</p>
          <template v-if="['alert', 'assign'].includes(op)">
            <BaseSelect v-model="form.owner_id" label="Responsável" required :error="form.errors.owner_id">
              <option v-for="person in people" :key="person.id" :value="person.id">{{ person.name }}</option>
            </BaseSelect>
            <BaseInput v-model="form.due_on" label="Prazo de avaliação" type="date" :min="today" required :error="form.errors.due_on" />
          </template>
          <Combobox v-if="op === 'link'" v-model="selected" title-label="Não conformidade em aberto" :load-options="cases" required placeholder="Número ou título" />
          <BaseTextarea v-if="['alert', 'assign', 'link'].includes(op)" v-model="form.reason" :label="op === 'alert' ? 'Problema identificado' : 'Motivo'" required maxlength="3000" :rows="4" :error="form.errors.reason" />
          <template v-if="op === 'assess'">
            <BaseTextarea v-model="form.assessment" label="Impacto e medidas tomadas" :rows="6" required maxlength="3000" :error="form.errors.assessment"
              placeholder="Que resultados foram revistos? Registe a contenção, as correcções e a comunicação necessária." />
            <BaseSelect v-model="form.disposition" label="Decisão proposta" required :error="form.errors.disposition">
              <option v-for="(label, value) in decisions" :key="value" :value="value">{{ label }}</option>
            </BaseSelect>
          </template>
          <template v-if="current && ['verify', 'return'].includes(op)">
            <p class="text-sm"><strong>{{ decisions[current.disposition] }}</strong><br />{{ current.assessment }}</p>
            <BaseTextarea v-model="form.verification" :label="op === 'return' ? 'O que falta esclarecer' : 'Evidência da verificação'" required maxlength="3000" :rows="5" :error="form.errors.verification" />
            <p v-if="op === 'verify'" class="text-sm pl-muted">A decisão ficará no histórico. O equipamento e os lotes de CQ mantêm a sua própria revisão.</p>
          </template>
          <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors)[0] }}</p>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="op = null">Voltar</button>
          <button type="submit" form="trace-work" class="ds-button ds-button-primary" :disabled="form.processing || (op === 'link' && !selected)">{{ ({ alert: 'Suspender e investigar', assess: 'Enviar para verificação', verify: 'Confirmar decisão', return: 'Devolver', assign: 'Guardar', link: 'Associar' })[op] }}</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
