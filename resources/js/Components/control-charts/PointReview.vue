<script setup>
import LinkedEquipment from '@/Components/LinkedEquipment.vue'
import { computed, nextTick, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import QualityDeviationLinks from '@/Components/QualityDeviationLinks.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import SlideOver from '@/Components/slide-over.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import { figure, pointReviewFields, refreshPointReview, signalReadings, states } from '@/Support/controlCharts.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  equipment: { type: Object, default: null },
  chart: { type: Object, required: true },
  point: { type: Object, required: true },
  points: { type: Array, required: true },
  rules: { type: Object, default: () => ({}) },
  history: { type: Array, default: () => [] },
  decisions: { type: Array, default: () => [] },
  canEdit: Boolean,
  canReport: Boolean,
})
const emit = defineEmits(['close'])
const { decision, confirm } = useConfirmation()
const original = ref(pointReviewFields(props.point))
const form = useForm({ ...original.value })
const conflicts = ref([])
const stale = computed(() => Boolean(form.errors.revision) || form.revision !== props.point.revision)
const readOnly = computed(() => !props.canEdit || form.processing || stale.value)
const evaluation = ref(null)
const changedNotice = ref(null)
const first = computed(() => props.point.first_signal)
const readings = computed(() => signalReadings(props.points, props.point))
const restoring = computed(() => props.point.excluded && !form.excluded)
const clearing = computed(() => Boolean(props.point.corrective_action && !form.corrective_action.trim()))
const requiresReason = computed(() => restoring.value || clearing.value)
const changed = computed(() => form.excluded !== props.point.excluded
  || (form.excluded && form.exclusion_reason.trim() !== (props.point.exclusion_reason || ''))
  || form.corrective_action.trim() !== (props.point.corrective_action || ''))
const blocked = computed(() => readOnly.value || !changed.value
  || (form.excluded && !form.exclusion_reason.trim()) || (requiresReason.value && !form.reason.trim()))

function reviewCurrent() {
  const update = refreshPointReview(original.value, form.data(), props.point)
  original.value = pointReviewFields(props.point)
  conflicts.value = [...conflicts.value, ...update.conflicts]
  form.defaults({ ...original.value })
  Object.assign(form, update.values)
  form.clearErrors()
  nextTick(() => evaluation.value?.focus())
}

function submit() {
  if (blocked.value) return
  form.transform(data => ({ ...data, reason: requiresReason.value ? data.reason : null }))
    .put(route('control-charts.points.update', [props.chart.id, props.point.id]), {
      preserveScroll: true,
      onSuccess: () => emit('close'),
      onError: () => nextTick(() => changedNotice.value?.focus()),
    })
}
function close() {
  if (form.processing) return false
  if (!form.isDirty && !conflicts.value.length) {
    emit('close')
    return false
  }
  confirm({ title: 'Descartar revisão?', description: 'As alterações ao ponto ainda não foram guardadas.', confirm: 'Descartar', cancel: 'Continuar a rever', variant: 'warning' })
    .then(leave => { if (leave) emit('close') })
  return false
}
</script>

<template>
  <div>
    <SlideOver size="narrow" :title="'Ponto ' + point.sequence + ' · ' + chart.name" :description="[figure(point.value) + (chart.unit ? ' ' + chart.unit : ''), point.measured_at, point.run_reference].filter(Boolean).join(' · ')" :disabled="form.processing" :before-close="close">
      <template #content>
        <ConfirmDialog v-if="decision" v-bind="decision" />
        <form id="control-point-review" class="grid gap-5 wrap-anywhere px-6 py-5" @submit.prevent="submit">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 ref="evaluation" tabindex="-1" class="pl-k">Avaliação actual</h3>
            <StatusChip :tone="states[point.state].tone">{{ point.state_label }}</StatusChip>
          </div>
          <p v-if="point.rule_labels.length" class="pl-banner pl-banner-bad p-4 text-sm">{{ point.rule_labels.join(' ') }}</p>
          <p v-if="point.source_issue" class="pl-banner pl-banner-warn p-4 text-sm">
            {{ point.source_issue }} O valor apresentado é o que foi registado na carta.
          </p>
          <div v-if="first" class="grid gap-1 border-l-2 bg-[var(--pl-layer)] px-4 py-3 text-sm" :class="point.needs_action ? 'border-[var(--pl-bad)]' : 'border-[var(--pl-line-strong)]'">
            <h3 class="font-semibold">Primeiro sinal registado · {{ formatDate(first.captured_at, true) }}</h3>
            <p>{{ first.rules.map(rule => rules[rule] || rule).join(' ') }}</p>
            <p v-if="first.limits" class="pl-num text-[var(--pl-muted)]">Linha central {{ figure(first.limits.centre) }} · Acção {{ first.limits.lower_action === null ? 'até ' : figure(first.limits.lower_action) + ' a ' }}{{ figure(first.limits.upper_action) }} {{ first.unit }}</p>
            <p v-if="point.historical_signal && point.needs_action" class="mt-1">Uma alteração da carta mudou a avaliação. O sinal original ainda precisa de uma acção.</p>
          </div>
          <details v-if="readings.length" class="border-y border-[var(--pl-line)] text-sm">
            <summary class="cursor-pointer py-3 font-semibold">{{ first ? 'Sequência do primeiro sinal' : 'Sequência do sinal' }} · {{ readings.length }}</summary>
            <ol class="mb-2 divide-y divide-[var(--pl-line)]">
              <li v-for="(row, index) in readings" :key="row.id" class="grid grid-cols-[auto_1fr_auto] items-baseline gap-3 py-2" :class="{ 'font-semibold': row.id === point.id }">
                <span class="pl-num">{{ row.sequence ? '#' + row.sequence : index + 1 + '.' }}</span>
                <span v-if="row.reading">
                  {{ row.reading.measured_at }}<span v-if="row.reading.run_reference" class="block text-[var(--pl-muted)]">{{ row.reading.run_reference }}</span>
                  <span v-if="row.reading.excluded" class="block text-[var(--pl-muted)]">Excluído depois do sinal</span>
                </span>
                <span v-else>Ponto indisponível</span>
                <span v-if="row.reading" class="pl-num">{{ figure(row.reading.value) }}</span>
              </li>
            </ol>
          </details>
          <dl class="pl-facts">
            <div v-if="chart.is_range" class="pl-fact"><dt>Réplicas</dt><dd class="pl-num">{{ figure(point.replicate_a) }} e {{ figure(point.replicate_b) }}</dd></div>
            <div v-if="point.sample_entry_url" class="pl-fact"><dt>Amostra</dt><dd><Link class="ds-link" :href="point.sample_entry_url">{{ point.sample_entry_code || 'Abrir amostra' }}</Link></dd></div>
            <div class="pl-fact"><dt>Registado por</dt><dd>{{ point.recorded_by || '—' }}</dd></div>
            <div v-if="point.notes" class="pl-fact"><dt>Notas</dt><dd>{{ point.notes }}</dd></div>
            <div v-if="point.corrective_action_at" class="pl-fact"><dt>Última acção</dt><dd>{{ point.corrective_action_by }} · {{ point.corrective_action_at }}</dd></div>
          </dl>
          <LinkedEquipment :panel="equipment" />
          <ReviewDecisions :decisions="decisions" source-type="chart_point" :source-id="point.id" />
          <QualityDeviationLinks origin="control_point" :source-id="point.id" :records="point.deviations"
            :can-report="canReport && !point.excluded && (point.historical_signal || !!point.source_issue || ['warning', 'out_of_control'].includes(point.state))" />
          <div v-if="stale" ref="changedNotice" tabindex="-1" class="ds-field-error" role="alert">
            {{ form.errors.revision || 'A avaliação mudou. Reveja os dados actuais antes de guardar.' }}
            <button type="button" class="block py-2 font-semibold underline" @click="reviewCurrent">Rever avaliação actualizada</button>
          </div>
          <div v-if="conflicts.length" class="pl-banner pl-banner-warn p-4 text-sm" role="status">
            <div class="grid min-w-0 gap-1">
              <strong>Outra revisão alterou estes campos.</strong>
              <p>Os campos mostram a última revisão guardada. Compare com o seu rascunho antes de continuar.</p>
              <ul class="mt-1 grid gap-1 border-t border-[var(--pl-line)] pt-2">
                <li v-for="(value, index) in conflicts" :key="index" class="whitespace-pre-wrap font-medium">{{ value }}</li>
              </ul>
            </div>
          </div>
          <BaseTextarea v-model="form.corrective_action" label="Acção tomada" :rows="3" maxlength="4000" :error="form.errors.corrective_action" :disabled="readOnly" placeholder="Registe a causa, a correcção e o seguimento da corrida." />
          <label class="flex items-start gap-3 text-sm">
            <CheckboxInput v-model="form.excluded" class="mt-1" :disabled="readOnly" />
            <span><strong class="block">Excluir o ponto</strong><span class="text-[var(--pl-muted)]">O valor permanece no registo e deixa de contar para as regras e os cálculos.</span></span>
          </label>
          <BaseTextarea v-if="form.excluded" v-model="form.exclusion_reason" label="Motivo da exclusão" required maxlength="2000" :rows="2" :error="form.errors.exclusion_reason" :disabled="readOnly" />
          <BaseTextarea v-if="requiresReason" v-model="form.reason" :label="restoring ? 'Motivo da reposição do ponto' : 'Motivo para retirar a acção'" required maxlength="2000" :rows="2" :error="form.errors.reason" :disabled="readOnly" />
          <details v-if="history.length" class="border-t border-[var(--pl-line)] text-sm">
            <summary class="cursor-pointer py-3 font-semibold">Histórico de revisão · {{ history.length }}</summary>
            <ol class="divide-y divide-[var(--pl-line)]">
              <li v-for="event in history" :key="event.id" class="grid gap-1 py-3">
                <strong>{{ event.by || 'Autor por identificar' }} · {{ event.at }}</strong>
                <span v-if="event.after.excluded">Excluído · {{ event.after.exclusion_reason }}</span>
                <span v-else-if="event.before.excluded">Ponto reposto</span>
                <span v-if="event.after.corrective_action">{{ event.after.corrective_action }}</span>
                <span v-else-if="event.before.corrective_action">Acção retirada · {{ event.before.corrective_action }}</span>
                <span v-if="event.source_issue" class="text-[var(--pl-muted)]">Na data da revisão · {{ event.source_issue }}</span>
                <span v-if="event.reason" class="text-[var(--pl-muted)]">{{ event.reason }}</span>
              </li>
            </ol>
          </details>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="close">{{ canEdit ? 'Cancelar' : 'Fechar' }}</button>
          <button v-if="canEdit" type="submit" form="control-point-review" class="ds-button ds-button-primary" :disabled="Boolean(blocked)">Guardar revisão</button>
        </div>
      </template>
    </SlideOver>
    <DraftGuard :dirty="(form.isDirty || conflicts.length > 0) && !form.processing" />
  </div>
</template>
