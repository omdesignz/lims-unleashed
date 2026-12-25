<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'

const props = defineProps({
  budget: { type: Object, required: true },
  prompts: { type: Object, required: true },
  types: { type: Object, required: true },
  hasEvidence: Boolean,
})
const emit = defineEmits(['closed'])
const form = useForm({ context_lab_id: props.budget.lab_id, revision: props.budget.revision, sources: [] })
const selected = computed(() => form.sources.length)
const save = computed(() => selected.value === 1 ? 'Registar 1 fonte' : selected.value ? 'Registar ' + selected.value + ' fontes' : 'Registar fontes')

function submit() {
  if (!selected.value) return form.setError('sources', 'Escolha pelo menos uma fonte.')
  form.post(route('uncertainty-budgets.plan-sources', props.budget.id), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" title="Identificar fontes" :description="budget.reference + ' · ' + budget.title" :save="save"
    :general="['revision', 'context_lab_id', 'history', 'workflow', 'sources']" @submit="submit" @closed="emit('closed')">
    <fieldset class="min-w-0">
      <legend class="text-sm font-semibold">Que contribuições se aplicam a esta medição?</legend>
      <p class="mt-2 text-sm text-[var(--pl-muted)]">Registe as fontes agora e quantifique cada uma antes da submissão.</p>
      <p v-if="hasEvidence" class="pl-banner mt-3 text-sm">Confira as evidências disponíveis. Se vai importar uma estimativa, deixe essa fonte por seleccionar.</p>
      <div class="mt-4 divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
        <label v-for="(prompt, key) in prompts" :key="key" class="flex cursor-pointer items-start gap-3 py-3 text-sm">
          <CheckboxInput v-model="form.sources" :value="key" class="ds-checkbox mt-1 shrink-0" @update:model-value="form.clearErrors('sources')" />
          <span>
            <span class="flex flex-wrap items-baseline gap-x-2">
              <strong>{{ prompt.title }}</strong>
              <span class="text-xs text-[var(--pl-muted)]">{{ types[prompt.type] }}</span>
            </span>
            <span class="mt-1 block text-[var(--pl-muted)]">{{ prompt.hint }}</span>
          </span>
        </label>
      </div>
    </fieldset>
    <p v-if="budget.status === 'approved'" class="pl-banner pl-banner-warn text-sm">As novas fontes entram na revisão. A versão aprovada mantém o cálculo original.</p>
  </FormPanel>
</template>
