<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { X } from '@lucide/vue'
import { figure, plain, readingSeries } from '@/Support/uncertainty.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ValidationSourcePicker from './ValidationSourcePicker.vue'

const props = defineProps({ budget: { type: Object, required: true } })
const emit = defineEmits(['closed'])
const form = useForm({ title: 'Precisão do controlo interno', controls: [], context_lab_id: props.budget.lab_id, budget_revision: props.budget.revision })
const busy = ref(false)
const warning = ref('')
const series = computed(() => readingSeries(form.controls.map(record => record.number).join(' ')))
const errors = computed(() => Object.entries(form.errors).filter(([field]) => field.startsWith('controls')).map(([, message]) => message))
function add(record) {
  if (!record) return
  warning.value = ''
  if (!record.eligible) {
    warning.value = 'A ficha precisa de um único resultado numérico aprovado no âmbito e na unidade deste orçamento.'
    return
  }
  if (form.controls.length && form.controls[0].group !== record.group) {
    warning.value = 'Escolha o mesmo produto, lote, método e matriz das restantes fichas.'
    return
  }
  form.clearErrors()
  form.controls.push(record)
}
function submit() {
  if (busy.value) return
  if (form.controls.length < 2) return form.setError('controls', 'Escolha pelo menos duas fichas diferentes.')
  if (series.value.error) return form.setError('controls', series.value.error)
  form.transform(data => ({
    ...data, source_type: 'method', budget_id: props.budget.id,
    controls: data.controls.map(({ id, revision }) => ({ id, revision })),
  })).post(route('uncertainty-sources.store'), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" title="Série de controlo interno" save="Associar série" :description="budget.reference + ' · ' + budget.title"
    :general="['revision', 'context_lab_id', 'budget_revision', 'budget_id', 'workflow', 'history', 'control']" @submit="submit" @closed="emit('closed')">
    <p class="text-sm">Escolha entre 2 e 30 fichas do mesmo produto, lote, método e matriz. Cada ficha deve ter uma decisão válida e uma leitura de {{ budget.parameter?.name }} em {{ budget.unit }}.</p>
    <BaseInput v-model="form.title" label="Fonte" required maxlength="255" :error="form.errors.title" />
    <ValidationSourcePicker v-if="form.controls.length < 30" kind="control" :validation="budget" uncertainty :excluded="form.controls"
      :error="warning || errors[0]" @update:model-value="add" @busy="busy = $event" />
    <ul v-if="form.controls.length" class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)] text-sm">
      <li v-for="(record, index) in form.controls" :key="record.id" class="flex items-center gap-3 py-2">
        <span class="min-w-0 flex-1 wrap-anywhere"><strong>{{ record.code || record.name }}</strong>
          <small class="block text-[var(--pl-muted)]">{{ formatDate(record.date) }} · {{ record.decision === 'trend_recorded' ? 'Tendência registada' : 'Libertado' }}</small>
        </span>
        <span class="pl-num">{{ plain(record.number) }} {{ budget.unit }}</span>
        <button type="button" class="ds-icon-button" :aria-label="'Remover ' + record.code" @click="form.controls.splice(index, 1); form.clearErrors(); warning = ''"><X aria-hidden="true" class="size-4" /></button>
      </li>
    </ul>
    <p v-if="form.controls.length > 1 && !series.error" class="pl-banner grid gap-1 text-sm" role="status">
      <strong class="pl-num">u = {{ figure(series.standard) }} {{ budget.unit }}</strong>
      <span>{{ series.count }} fichas · Desvio-padrão da série · {{ series.degrees }} {{ series.degrees === 1 ? 'grau de liberdade' : 'graus de liberdade' }}</span>
    </p>
    <p class="text-sm text-[var(--pl-muted)]">O orçamento conserva a ligação às fichas. Se uma decisão ou leitura mudar, a contribuição fica por rever.</p>
  </FormPanel>
</template>
