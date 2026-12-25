<script setup>
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { ArrowDownToLine } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { showFigure } from '@/Utils/proficiencyRound.mjs'
import SampleForm from './SampleForm.vue'

/** The sample of the round, tested on the bench like any other, and the approved results it can hand over. */
const props = defineProps({
  round: { type: Object, required: true },
  sample: { type: Object, default: null },
  can: { type: Object, required: true },
  held: Boolean,
})
const choosing = ref(false)
const form = useForm({})
const editable = computed(() => props.can.sample && props.round.status !== 'closed')
const ready = computed(() => (props.sample?.results ?? []).filter(result => !result.issue).length)
const usable = computed(() => editable.value && props.can.results && ready.value > 0 && ['planned', 'in_progress'].includes(props.round.status))
const error = computed(() => Object.values(form.errors)[0])
const use = () => form.transform(() => ({ revision: props.round.revision })).post(route('proficiency_tests.sample.results', props.round.id), { preserveScroll: true })
const release = () => form.transform(() => ({ revision: props.round.revision, sample_entry_id: null })).put(route('proficiency_tests.sample', props.round.id), { preserveScroll: true })
</script>

<template>
  <section class="pl-panel" aria-labelledby="sample-title">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 id="sample-title" class="pl-k">Amostra</h2>
      <button v-if="sample && editable" type="button" class="ds-table-action" :disabled="held || form.processing" @click="release">Retirar</button>
    </header>
    <div class="grid gap-3 p-4 text-sm">
      <template v-if="sample">
        <div>
          <component :is="sample.url ? Link : 'span'" :href="sample.url || undefined" class="font-medium" :class="{ 'ds-link': sample.url }">{{ sample.code }}</component>
          <p class="text-[var(--pl-muted)]">{{ sample.name }}<template v-if="sample.received_at">, recebida em {{ formatDate(sample.received_at) }}</template></p>
        </div>
        <p v-if="['restricted', 'rejected'].includes(sample.conditioning)" class="font-medium text-[var(--pl-bad)]">Acondicionamento {{ sample.conditioning === 'restricted' ? 'com restrições' : 'rejeitado' }} na recepção.</p>
        <ul v-if="sample.results?.length" class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
          <li v-for="(result, index) in sample.results" :key="index" class="flex flex-wrap items-baseline justify-between gap-x-3 py-2">
            <span>{{ result.name }}</span>
            <span v-if="result.value !== null" class="pl-num">{{ showFigure(result.value, 6) }}{{ result.uncertainty === null ? '' : ` ± ${showFigure(result.uncertainty, 6)}` }} {{ result.unit }}</span>
            <span v-if="result.issue" class="w-full text-xs text-[var(--pl-muted)]">{{ result.issue }}</span>
          </li>
        </ul>
        <button v-if="usable" type="button" class="ds-button ds-button-secondary justify-self-start" :disabled="held || form.processing" @click="use"><ArrowDownToLine aria-hidden="true" /> Usar resultados aprovados</button>
      </template>
      <template v-else>
        <p class="text-[var(--pl-muted)]">Dê entrada da amostra na recepção como interlaboratorial e associe-a aqui. Os resultados aprovados passam para a ronda sem serem reescritos.</p>
        <button v-if="editable" type="button" class="ds-button ds-button-secondary justify-self-start" :disabled="held" @click="choosing = true">Associar amostra</button>
      </template>
      <p v-if="error" role="alert" class="ds-field-error">{{ error }}</p>
    </div>
    <SampleForm v-if="choosing" :round="round" @closed="choosing = false" />
  </section>
</template>
