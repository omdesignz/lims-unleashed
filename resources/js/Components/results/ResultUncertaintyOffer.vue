<script>
import { ref } from 'vue'

const budgets = ref([])
const pending = ref(false)
const failed = ref(false)
let key = null
let loadedAt = 0
let request = null

// Share a request across the rows of one laboratory sheet. Discard replies from a previous laboratory.
async function load(lab, user, force = false) {
  const identity = user + '/' + lab
  if (key === identity && (pending.value || (!force && Date.now() - loadedAt < 30000))) return
  request?.abort()
  const controller = new AbortController()
  request = controller
  if (key !== identity) budgets.value = []
  key = identity
  failed.value = false
  pending.value = true
  try {
    const response = await fetch(route('results.uncertainty-options', { context_lab_id: lab }), {
      signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store',
    })
    if (!response.ok) throw new Error('Falha ao consultar os orçamentos')
    const options = await response.json()
    if (!controller.signal.aborted) {
      budgets.value = options
      loadedAt = Date.now()
    }
  } catch {
    if (!controller.signal.aborted) {
      budgets.value = []
      failed.value = true
    }
  } finally {
    if (!controller.signal.aborted) pending.value = false
  }
}
</script>

<script setup>
import { computed, onMounted, watch } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { usePage } from '@inertiajs/vue3'
import { usePermission } from '@/Composables/usePermissions'
import { budgetLabel, chooseUncertainty, figure, manualUncertainty, plain, replacementIssue, resultOffers } from '@/Support/uncertainty.mjs'
import { toNumber } from '@/Support/calibration.mjs'

const props = defineProps({
  id: { type: String, required: true },
  result: { type: Object, required: true },
  draft: { type: Object, default: null },
  value: { type: [String, Number, null], default: null },
  readOnly: Boolean,
  error: { type: String, default: '' },
})
const emit = defineEmits(['change'])
const page = usePage()
const { hasPermission } = usePermission()
const lab = computed(() => page.props.laboratory?.active_lab?.id)
const actor = computed(() => page.props.auth?.user?.id ?? page.props.user?.id)
const fields = computed(() => props.draft || props.result)
const previous = computed(() => props.result.uncertainty_snapshot)
const manualIssue = computed(() => replacementIssue(props.result, fields.value))
const linked = computed(() => Boolean(fields.value.uncertainty_budget_id))
const label = computed(() => fields.value.uncertainty_label || budgetLabel(previous.value))
const offers = computed(() => resultOffers(budgets.value, props.result, props.value))
const applied = computed(() => offers.value.find(offer => offer.id === fields.value.uncertainty_budget_id
  && offer.revision === fields.value.uncertainty_revision && !offer.outside))
const stale = computed(() => linked.value && !pending.value && !failed.value
  && (!applied.value || applied.value.value !== toNumber(fields.value.uncertainty_value)))
const candidates = computed(() => offers.value.filter(offer => !applied.value || stale.value || offer.id !== applied.value.id))
const lastReplacement = computed(() => props.result.extra_data?.uncertainty_changes?.at?.(-1))
const limitation = computed(() => applied.value?.limitation ?? (linked.value ? previous.value?.limitation : null))
const unit = computed(() => props.result.unit_label || props.result.unit_id?.label || props.result.unit_id?.code)
const factor = computed(() => fields.value.uncertainty_coverage_factor)
const budgetFactor = computed(() => applied.value?.approved_result.coverage_factor ?? previous.value?.budget_factor)
const displayed = computed(() => {
  const value = fields.value.uncertainty_value
  return linked.value && value != null ? String(value).replace('.', ',') : value
})
const version = computed(() => applied.value?.version ?? (previous.value?.revision === fields.value.uncertainty_revision ? previous.value?.version : null))
const canOpen = computed(() => linked.value && version.value && hasPermission(['view_parameters', 'manage_uncertainty_sources']))
const refresh = (force = true) => load(lab.value, actor.value, force)
onMounted(() => refresh(false))
watch([lab, actor], () => refresh(false))

function choose(offer) {
  const choice = chooseUncertainty(props.result, offer)
  if (choice) emit('change', choice)
}

// Recalculate only a version that the analyst has explicitly chosen.
watch(() => props.value, () => {
  if (!props.readOnly && applied.value) choose(applied.value)
})
</script>

<template>
  <div class="ds-field-group min-w-0">
    <p v-if="readOnly" class="ds-table-heading">Incerteza<template v-if="factor"> (k = {{ plain(factor) }})</template></p>
    <label v-else class="ds-field-label" :for="id">Incerteza<template v-if="factor"> expandida (k = {{ plain(factor) }})</template></label>
    <p v-if="readOnly" class="ds-heading mt-2 text-sm">{{ displayed ?? 'Por indicar' }} <span v-if="fields.uncertainty_value != null">{{ unit }}</span></p>
    <BaseInput v-else :id="id" data-bare class="ds-field mt-2" :model-value="displayed" inputmode="decimal"
      :readonly="linked" :aria-invalid="!!error || stale || !!manualIssue" @update:model-value="value => !linked && emit('change', { uncertainty_value: value || null })" />
    <div class="mt-1 grid gap-1 text-xs leading-relaxed text-[var(--pl-muted)]">
      <p v-if="linked" class="flex flex-wrap items-baseline gap-x-2">
        <strong class="text-[var(--pl-fg)]">{{ label }}</strong>
        <a v-if="canOpen" class="ds-link" :aria-label="'Descarregar orçamento ' + label" :href="route('uncertainty-budgets.pdf', { budget: fields.uncertainty_budget_id, version })">PDF</a>
        <span v-if="!readOnly && applied">{{ applied.title }}</span>
        <button v-if="!readOnly" type="button" class="ds-link" @click="emit('change', manualUncertainty(result))">Usar valor manual</button>
      </p>
      <p v-if="linked && budgetFactor && Number(factor) !== Number(budgetFactor)">Ajustado de k = {{ plain(budgetFactor) }} para k = {{ plain(factor) }} do perfil.</p>
      <p v-if="limitation" class="text-[var(--pl-warn)]">Utilização limitada · {{ limitation }}</p>
      <p v-if="error" class="ds-field-error" role="alert">
        {{ error }}
        <button v-if="!failed && !stale" type="button" class="ds-link" :disabled="pending" @click="refresh()">Actualizar lista</button>
      </p>
      <p v-if="failed || stale" class="text-[var(--pl-bad)]" role="alert">
        {{ failed ? 'Não foi possível consultar os orçamentos.' : 'Confirme a versão e o intervalo antes de prosseguir.' }}
        <button type="button" class="ds-link" @click="refresh()">Actualizar lista</button>
      </p>
      <template v-if="!readOnly">
        <template v-if="!linked && previous">
          <BaseTextarea :id="id + '-reason'" label="Motivo da substituição" required :rows="2" :minlength="5" :maxlength="2000"
            :model-value="fields.uncertainty_manual_reason" @update:model-value="reason => emit('change', { uncertainty_manual_reason: reason })" />
        </template>
        <p v-if="manualIssue" class="ds-field-error" role="status">{{ manualIssue }}</p>
        <p v-if="pending && linked" role="status">A confirmar a versão…</p>
        <div v-for="offer in candidates" :key="offer.id" class="min-w-0">
          <span v-if="offer.outside">{{ budgetLabel(offer) }} · Fora do intervalo {{ plain(offer.approved_result.range_min) || '−∞' }} a {{ plain(offer.approved_result.range_max) || '+∞' }} {{ unit }}</span>
          <template v-else>
            <button type="button" class="ds-link text-left" :disabled="pending" @click="choose(offer)">
              Usar ± {{ figure(offer.value) }} {{ unit }} de {{ budgetLabel(offer) }} · k = {{ plain(offer.factor) }}
            </button>
            <span class="block">{{ [offer.title, offer.method, offer.matrix].filter(Boolean).join(' · ') }}</span>
            <span v-if="offer.factor !== Number(offer.approved_result.coverage_factor)" class="block">k do perfil aplicado · k do orçamento = {{ plain(offer.approved_result.coverage_factor) }}</span>
            <span v-if="offer.limitation" class="block text-[var(--pl-warn)]">Utilização limitada · {{ offer.limitation }}</span>
          </template>
        </div>
      </template>
      <template v-else>
        <p v-if="!linked && fields.uncertainty_value != null">Valor manual</p>
        <p v-if="!linked && (fields.uncertainty_manual_reason || lastReplacement?.reason)">Substituição · {{ fields.uncertainty_manual_reason || lastReplacement.reason }}</p>
        <span v-if="!linked && candidates.some(offer => !offer.outside)" class="text-[var(--pl-accent)]">Orçamento disponível ao editar</span>
      </template>
    </div>
  </div>
</template>
