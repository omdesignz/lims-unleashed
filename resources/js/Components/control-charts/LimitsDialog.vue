<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'
import { figure, judge, proposedLimits } from '@/Support/controlCharts.mjs'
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
const form = useForm({ since: '', limits_basis: '' })
const included = computed(() => props.points.filter(point => !point.excluded))
const chosen = computed(() => included.value.filter(point => !form.since || point.measured_at_iso >= form.since))
const proposal = computed(() => proposedLimits(props.chart.is_range, chosen.value.map(point => Number(point.value)), props.minimum))
const bad = limits => judge(props.points, limits).filter(point => point.state === 'out_of_control').length
const rows = computed(() => [
  [props.chart.is_range ? 'Amplitude média' : 'Linha central', props.limits?.centre, proposal.value?.centre],
  ...(props.chart.is_range ? [] : [['Desvio-padrão', props.chart.standard_deviation, proposal.value?.deviation]]),
  ['Limite superior de acção', props.limits?.upper_action, proposal.value?.limits.upper_action],
  ...(props.chart.is_range ? [] : [['Limite inferior de acção', props.limits?.lower_action, proposal.value?.limits.lower_action]]),
])
const last = ref('')
function take(amount) {
  last.value = amount
  form.since = amount ? included.value.at(-Math.min(amount, included.value.length))?.measured_at_iso ?? '' : ''
}
const submit = () => form.post(route('control-charts.limits', props.chart.id), { preserveScroll: true, onSuccess: () => emit('close') })
</script>

<template>
  <SlideOver size="narrow" title="Calcular limites" description="Use um período em que o método esteve sob controlo." :disabled="form.processing" @closed="$emit('close')">
    <template #content>
      <form id="control-limits" class="grid gap-6 px-6 py-5" @submit.prevent="submit">
        <div class="pl-segmented" aria-label="Pontos a usar">
          <button type="button" :aria-pressed="!form.since" @click="take('')">Todos</button>
          <button v-for="amount in [20, 30, 60].filter(value => value < included.length)" :key="amount" type="button" :aria-pressed="last === amount && !!form.since" @click="take(amount)">Últimos {{ amount }}</button>
        </div>
        <BaseInput v-model="form.since" type="date" label="Desde" :error="form.errors.since" @update:model-value="last = ''" />
        <p v-if="form.errors.limits" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.limits }}</p>
        <p v-if="!proposal" class="pl-banner pl-banner-warn p-4 text-sm">{{ counted(chosen.length, 'ponto incluído', 'pontos incluídos') }} neste período. São precisos pelo menos {{ minimum }}, com valores que variem.</p>
        <template v-else>
          <DataTable :stack="false" class="cc-compare">
            <thead><tr><th scope="col"><span class="sr-only">Limite</span></th><th scope="col">Agora</th><th scope="col">Com {{ chosen.length }} pontos</th></tr></thead>
            <tbody><tr v-for="[name, now, then] in rows" :key="name"><th scope="row">{{ name }}</th><td>{{ figure(now) }}</td><td><b>{{ figure(then) }}</b></td></tr></tbody>
            <tfoot><tr><th scope="row">Pontos fora de controlo</th><td>{{ limits ? bad(limits) : '—' }}</td><td><b>{{ bad(proposal.limits) }}</b></td></tr></tfoot>
          </DataTable>
          <p v-if="chosen.length < recommended" class="text-sm text-[var(--pl-muted)]">Com menos de {{ recommended }} pontos os limites são provisórios. Volte a calculá-los quando tiver mais.</p>
        </template>
        <BaseTextarea v-model="form.limits_basis" label="Fundamento" :rows="3" :error="form.errors.limits_basis" maxlength="2000" placeholder="Em branco, fica o número de pontos e o período." />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="$emit('close')">Cancelar</button>
        <button type="submit" form="control-limits" class="ds-button ds-button-primary" :disabled="form.processing || !proposal">Usar estes limites</button>
      </div>
    </template>
  </SlideOver>
</template>

<style scoped>
.cc-compare { width: 100%; border: 1px solid var(--pl-line); font-size: var(--type-body); }
.cc-compare th, .cc-compare td { border-bottom: 1px solid var(--pl-line); padding: 10px 12px; text-align: right; font-variant-numeric: tabular-nums; }
.cc-compare th:first-child { text-align: left; font-weight: 500; }
.cc-compare thead th { background: var(--pl-layer); color: var(--pl-muted); font-size: var(--type-caption); font-weight: 500; }
.cc-compare td { font-family: var(--pl-mono); }
.cc-compare tfoot th, .cc-compare tfoot td { border-top: 1px solid var(--pl-line-strong); border-bottom: 0; }
</style>
