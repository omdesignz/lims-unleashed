<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'
import { figure, limitImpact, limitWindow, proposedLimits } from '@/Support/controlCharts.mjs'
import { counted } from '@/Utils/presentation.mjs'

/**
 * Limits taken from the chart's own points. What they would change is shown before
 * they are set: a limit that quietly turns past points bad, or good, is a decision.
 */
const props = defineProps({
  chart: { type: Object, required: true },
  points: { type: Array, required: true },
  limits: { type: Object, default: null },
  minimum: { type: Number, default: 10 },
  recommended: { type: Number, default: 20 },
})
const emit = defineEmits(['close'])
const form = useForm({ since: '', last_points: null, limits_basis: '', revision: props.chart.limits_revision })
const stale = computed(() => Boolean(form.errors.revision) || form.revision !== props.chart.limits_revision)
const included = computed(() => limitWindow(props.points))
const chosen = computed(() => limitWindow(props.points, form.since, form.last_points))
const conflicts = computed(() => chosen.value.filter(point => point.source_issue))
const proposal = computed(() => conflicts.value.length ? null : proposedLimits(props.chart.is_range, chosen.value.map(point => Number(point.value)), props.minimum))
const currentOut = computed(() => props.points.filter(point => point.state === 'out_of_control').length)
const impact = computed(() => proposal.value && limitImpact(props.points, proposal.value.limits))
const rows = computed(() => [
  [props.chart.is_range ? 'Amplitude média' : 'Linha central', props.limits?.centre, proposal.value?.centre],
  ...(props.chart.is_range ? [] : [['Desvio-padrão', props.chart.standard_deviation, proposal.value?.deviation]]),
  ['Limite superior de acção', props.limits?.upper_action, proposal.value?.limits.upper_action],
  ...(props.chart.is_range ? [] : [['Limite inferior de acção', props.limits?.lower_action, proposal.value?.limits.lower_action]]),
])
function take(amount) {
  form.last_points = amount
  form.since = ''
  form.clearErrors('since', 'last_points', 'limits')
}
function refreshPreview() {
  form.revision = props.chart.limits_revision
  form.clearErrors('revision')
}
const submit = () => !stale.value && proposal.value && !form.processing && form.post(route('control-charts.limits', props.chart.id), { preserveScroll: true, onSuccess: () => emit('close') })
</script>

<template>
  <SlideOver size="narrow" title="Calcular limites" description="Use um período em que o método esteve sob controlo." :disabled="form.processing" @closed="$emit('close')">
    <template #content>
      <form id="control-limits" class="grid gap-6 px-6 py-5" @submit.prevent="submit">
        <div class="pl-segmented" aria-label="Pontos a usar">
          <button type="button" :aria-pressed="!form.since && !form.last_points" @click="take(null)">Todos</button>
          <button v-for="amount in [20, 30, 60].filter(value => value < included.length)" :key="amount" type="button" :aria-pressed="form.last_points === amount" @click="take(amount)">Últimos {{ amount }}</button>
        </div>
        <BaseInput v-model="form.since" type="date" label="Ou desde uma data" :error="form.errors.since || form.errors.last_points" @update:model-value="form.last_points = null; form.clearErrors('since', 'last_points', 'limits')" />
        <p v-if="chosen.length" class="text-sm text-[var(--pl-muted)]">
          {{ counted(chosen.length, 'ponto incluído', 'pontos incluídos') }} · {{ chosen[0].measured_at }} a {{ chosen.at(-1).measured_at }}
          <span v-if="points.length !== included.length" class="block">{{ counted(points.length - included.length, 'ponto excluído da carta', 'pontos excluídos da carta') }}</span>
        </p>
        <div v-if="stale" role="alert" class="grid justify-items-start gap-2 text-sm text-[var(--pl-bad)]">
          {{ form.errors.revision || 'A carta foi actualizada.' }}
          <button type="button" class="ds-button ds-button-secondary" @click="refreshPreview">Rever com os dados actuais</button>
        </div>
        <p v-if="form.errors.limits && !conflicts.length" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.limits }}</p>
        <p v-if="conflicts.length" class="pl-banner pl-banner-warn p-4 text-sm" role="alert">
          Origem por confirmar · {{ conflicts.map(point => '#' + point.sequence).join(', ') }}. Reveja os pontos afectados ou escolha outro período.
        </p>
        <p v-else-if="!proposal" class="pl-banner pl-banner-warn p-4 text-sm">São precisos pelo menos {{ minimum }}, com valores que variem.</p>
        <template v-else>
          <div class="min-w-0 overflow-x-auto">
            <DataTable :stack="false" class="cc-compare">
              <thead><tr><th scope="col"><span class="sr-only">Limite</span></th><th scope="col">Agora</th><th scope="col">Com {{ counted(chosen.length, 'ponto') }}</th></tr></thead>
              <tbody><tr v-for="[name, now, then] in rows" :key="name"><th scope="row">{{ name }}</th><td>{{ figure(now) }}</td><td><b>{{ figure(then) }}</b></td></tr></tbody>
              <tfoot>
                <tr><th scope="row">Fora de controlo</th><td>{{ limits ? currentOut : '—' }}</td><td><b>{{ impact.out }}</b></td></tr>
                <tr><th scope="row">Acções pendentes</th><td>{{ impact.open }}</td><td><b>{{ impact.pending }}</b></td></tr>
              </tfoot>
            </DataTable>
          </div>
          <div v-if="impact.pending" class="grid gap-1 text-sm">
            <p v-if="impact.newSignals.length" class="font-medium text-[var(--pl-bad)]">
              {{ counted(impact.newSignals.length, 'novo sinal', 'novos sinais') }} · {{ impact.newSignals.slice(0, 6).map(sequence => '#' + sequence).join(', ') }}{{ impact.newSignals.length > 6 ? '…' : '' }}
            </p>
            <p v-if="impact.open">Os sinais anteriores sem acção continuam em aberto.</p>
          </div>
          <p v-if="chosen.length < recommended" class="text-sm text-[var(--pl-muted)]">Com menos de {{ recommended }} pontos os limites são provisórios. Volte a calculá-los quando tiver mais.</p>
        </template>
        <BaseTextarea v-model="form.limits_basis" label="Fundamento" :rows="3" :error="form.errors.limits_basis" maxlength="2000" placeholder="Em branco, fica o número de pontos e o período." />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="$emit('close')">Cancelar</button>
        <button type="submit" form="control-limits" class="ds-button ds-button-primary" :disabled="form.processing || stale || !proposal">Usar estes limites</button>
      </div>
    </template>
  </SlideOver>
</template>

<style scoped>
.cc-compare { width: 100%; border: 1px solid var(--pl-line); font-size: var(--type-body); }
.cc-compare th, .cc-compare td { border-bottom: 1px solid var(--pl-line); padding: 10px 12px; text-align: right; font-variant-numeric: tabular-nums; }
.cc-compare th:first-child { text-align: left; font-weight: 500; }
.cc-compare thead th { background: var(--pl-layer); color: var(--pl-muted); font-size: var(--type-caption); font-weight: 500; }
.cc-compare td { font-family: var(--pl-mono); white-space: nowrap; overflow-wrap: normal; }
.cc-compare th:not(:first-child) { width: 29%; white-space: normal; }
.cc-compare tfoot th, .cc-compare tfoot td { border-top: 1px solid var(--pl-line-strong); border-bottom: 0; }
@media (max-width: 480px) {
  .cc-compare th, .cc-compare td { padding: 8px 6px; font-size: var(--type-caption); }
  .cc-compare th:first-child { white-space: normal; overflow-wrap: normal; }
}
</style>
