<script setup>
import { nextTick, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import Combobox from '@/Components/combobox.vue'
import { sourceOptions } from '@/Support/improvements.mjs'

const props = defineProps({
  form: { type: Object, required: true },
  types: { type: [Object, Array], required: true },
  links: { type: Array, default: () => [] },
  url: { type: String, required: true },
  optional: Boolean,
})
const control = ref(null)
watch(() => props.form.lookup, () => {
  props.form.candidate = null
  props.form.clearErrors('source_type', 'source_id', 'source_stamp', 'period_start')
})
watch(() => props.form.candidate, () => props.form.clearErrors('source_id', 'source_stamp', 'period_start'))

async function select(candidate) {
  props.form.candidate = candidate
  await nextTick()
  control.value?.querySelector(candidate ? 'button' : '[role="combobox"]')?.focus({ preventScroll: true })
}

function load(term, apply) {
  const lookup = props.form.lookup
  return new Promise((resolve, reject) => {
    router.get(props.url, { lookup, term: term.trim().slice(0, 150) }, {
      only: ['sourceChoices'], preserveScroll: true, preserveState: true, preserveUrl: true, replace: true,
      onSuccess: page => {
        if (props.form.lookup === lookup) apply(sourceOptions(page.props.sourceChoices, props.links))
        resolve()
      },
      onCancel: () => resolve([]), onError: () => reject(new Error()),
      onHttpException: () => { reject(new Error()); return false },
      onNetworkError: () => { reject(new Error()); return false },
    })
  })
}
</script>

<template>
  <div class="grid min-w-0 gap-4">
    <BaseSelect v-model="form.lookup" label="Origem" :required="!optional" :error="form.errors.source_type">
      <option v-if="optional" value="">Observação da equipa</option>
      <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
    </BaseSelect>
    <template v-if="form.lookup">
      <div ref="control" class="min-w-0">
        <div v-if="form.candidate" class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
          <div class="grid min-w-0 flex-1 basis-60 gap-1 text-sm wrap-anywhere" aria-live="polite">
            <p><strong>{{ form.candidate.source.reference }}</strong> · {{ form.candidate.source.state }}</p>
            <p>{{ [form.candidate.source.title, form.candidate.source.detail].filter(Boolean).join(' · ') }}</p>
            <p v-if="form.candidate.usage" class="ds-field-hint">{{ form.candidate.usage }}</p>
          </div>
          <button type="button" class="ds-link min-h-9 text-sm" @click="select(null)">Trocar registo</button>
        </div>
        <Combobox v-else :key="form.lookup" :load-options="load" @update:model-value="select"
          :title-label="form.lookup === 'quality_objective' ? 'Objectivo e período' : 'Registo de origem'"
          placeholder="Procurar por referência ou descrição" :has-error="!!form.errors.source_id" no-results-text="Nenhum registo disponível." />
      </div>
      <p v-if="form.errors.source_id || form.errors.source_stamp || form.errors.period_start" role="alert" class="ds-field-error">
        {{ form.errors.source_id || form.errors.source_stamp || form.errors.period_start }}
      </p>
      <p class="ds-field-hint">O acesso a esta melhoria e ao seu histórico fica limitado a quem pode consultar todas as origens.</p>
    </template>
  </div>
</template>
