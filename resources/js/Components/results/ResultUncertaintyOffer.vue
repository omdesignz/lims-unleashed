<script>
import { ref } from 'vue'

// Every row of a results sheet asks the same question, so each laboratory is asked once.
const budgets = ref([])
let asked = null
function load(laboratory) {
  if (asked === laboratory) return
  asked = laboratory
  budgets.value = []
  fetch(route('results.uncertainty-options'), { headers: { Accept: 'application/json' } })
    .then(response => (response.ok ? response.json() : []))
    .then(found => { if (asked === laboratory) budgets.value = found })
    .catch(() => { asked = null })
}
</script>

<script setup>
import { computed, onMounted } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { figure, offersFor } from '@/Support/uncertainty.mjs'

/** Offers the uncertainty of an approved budget for the value being recorded. */
const props = defineProps({
  modelValue: { type: [String, Number, null], default: null },
  parameterId: { type: [Number, String, null], default: null },
  value: { type: [String, Number, null], default: null },
  unit: { type: String, default: '' },
  coverageFactor: { type: [String, Number, null], default: null },
})
const emit = defineEmits(['update:modelValue'])
const laboratory = usePage().props.laboratory?.active_lab?.id ?? 0
onMounted(() => load(laboratory))
const offers = computed(() => offersFor(budgets.value, { parameterId: Number(props.parameterId), value: props.value, unit: props.unit, coverageFactor: props.coverageFactor }))
const used = offer => Number(String(props.modelValue ?? '').replace(',', '.')) === offer.value && props.modelValue !== null && props.modelValue !== ''
</script>

<template>
  <div v-if="offers.length" class="mt-2 grid gap-1 text-xs text-[var(--pl-muted)]">
    <p v-for="offer in offers" :key="offer.id">
      <template v-if="offer.outside">Fora do intervalo de {{ offer.reference }}</template>
      <template v-else-if="used(offer)">De {{ offer.reference }}{{ offers.length > 1 && offer.matrix ? `, ${offer.matrix}` : '' }}</template>
      <button v-else type="button" class="ds-link text-left" :title="offer.title" @click="emit('update:modelValue', String(offer.value))">Usar ± {{ figure(offer.value) }} de {{ offer.reference }}{{ offers.length > 1 && offer.matrix ? `, ${offer.matrix}` : '' }}</button>
    </p>
  </div>
</template>
