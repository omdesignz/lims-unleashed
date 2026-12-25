<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import ImprovementSource from './ImprovementSource.vue'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { observationFrom, sourceFields } from '@/Support/improvements.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  labId: { type: Number, required: true }, today: { type: String, required: true }, nextWeek: { type: String, required: true },
  source: { type: Object, default: null }, attachable: { type: Array, default: () => [] },
  sourceTypes: { type: [Object, Array], required: true }, areas: { type: Object, required: true }, priorities: { type: Object, required: true },
  item: { type: Object, default: null }, people: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])
const { item, source } = props
const form = useForm({
  title: item?.title ?? '', priority: item?.priority ?? 'normal',
  area: item?.area ?? (['rating', 'complaint'].includes(source?.type) ? 'customers' : 'management'),
  opportunity: item?.opportunity ?? observationFrom(source),
  benefit: item?.benefit ?? '', lookup: '', candidate: null,
  owner_id: item?.owner_id ?? null, decide_by: item && item.decide_by >= props.today ? item.decide_by : props.nextWeek,
  note: '', existing: false, project_id: null,
})
const mode = computed(() => item ? 'edit' : form.existing ? 'link' : 'create')
watch(() => form.candidate, (choice, previous) => {
  form.opportunity = observationFrom(choice?.source, form.opportunity, previous?.source)
})
const selected = computed(() => props.attachable.find(row => row.id === form.project_id))
const labels = computed(() => ({
  edit: ['Rever proposta', 'Guardar alterações'], link: ['Associar a uma melhoria', 'Associar origem'], create: ['Propor melhoria', 'Enviar proposta'],
})[mode.value])
watch(() => form.existing, () => form.clearErrors())
function submit() {
  if (form.processing) return
  const destination = item ?? selected.value
  if (form.existing && !selected.value) return form.setError('project_id', 'Escolha uma melhoria.')
  if (form.lookup && !form.candidate) return form.setError('source_id', 'Escolha um registo de origem.')
  const context = { context_lab_id: props.labId }
  const definition = { title: form.title, opportunity: form.opportunity, benefit: form.benefit, area: form.area, priority: form.priority }
  const origin = sourceFields(source ?? form.candidate?.source)
  const payload = {
    create: { ...definition, ...origin },
    link: { operation: 'link', revision: selected.value?.revision, ...origin },
    edit: { operation: 'edit', revision: item?.revision, ...definition, note: form.note, owner_id: form.owner_id, decide_by: form.decide_by },
  }[mode.value]
  const url = mode.value === 'create' ? route('improvements.store') : route('improvements.work', destination.id)
  form.transform(() => ({ ...context, ...payload })).post(url, {
    preserveScroll: !!item, preserveState: 'errors', onSuccess: () => emit('closed', true), ...reviewErrors(form),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="labels[0]" :save="labels[1]" size="wide"
    :description="item ? item.reference : 'A proposta é interna. A equipa de qualidade avalia a oportunidade antes de atribuir acções.'"
    :general="['revision', 'context_lab_id', 'history', 'request', 'operation', ...(source ? ['source_id', 'source_stamp', 'source_type', 'period_start'] : [])]"
    @submit="submit" @closed="emit('closed', false)">
    <div v-if="source" class="grid min-w-0 gap-3">
      <div class="grid gap-1 text-sm wrap-anywhere">
        <p class="pl-k">{{ sourceTypes[source.type] }} · {{ source.reference }}</p>
        <strong>{{ source.title }}</strong><p v-if="source.detail">{{ source.detail }}</p><p>{{ source.state }}</p>
      </div>
      <p class="ds-field-hint">Só quem tem acesso à origem pode consultar esta melhoria e o seu histórico.</p>
      <div v-if="attachable.length" class="pl-segmented flex-wrap" role="group" aria-label="Destino da origem">
        <button type="button" :aria-pressed="!form.existing" @click="form.existing = false">Nova proposta</button>
        <button type="button" :aria-pressed="form.existing" @click="form.existing = true">Associar a uma melhoria</button>
      </div>
    </div>
    <ImprovementSource v-else-if="!item && Object.keys(sourceTypes).length" :form="form" :types="sourceTypes" :url="route('improvements.index')" optional />
    <RecordSelect v-if="form.existing" v-model="form.project_id" :records="attachable.map(row => ({ id: row.id, name: row.title, code: row.reference }))"
      label="Melhoria em avaliação ou revisão" required :error="form.errors.project_id" />
    <template v-else>
      <BaseInput v-model="form.title" label="O que pretende melhorar?" required maxlength="200" placeholder="Ex. Antecipar a confirmação dos prazos" :error="form.errors.title" />
      <div class="grid min-w-0 gap-4 sm:grid-cols-2">
        <BaseSelect v-model="form.area" label="Área" required :error="form.errors.area">
          <option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <BaseSelect v-model="form.priority" label="Prioridade" required :error="form.errors.priority">
          <option v-for="(label, key) in priorities" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
      </div>
      <BaseTextarea v-model="form.opportunity" label="O que observou?" required maxlength="4000" :rows="3" :error="form.errors.opportunity"
        placeholder="Descreva a situação actual e como a identificou." />
      <BaseTextarea v-model="form.benefit" label="Benefício esperado" required maxlength="4000" :rows="3" :error="form.errors.benefit"
        placeholder="Quem beneficia e que mudança se espera observar?" />
      <template v-if="item">
        <RecordSelect v-model="form.owner_id" label="Responsável pela proposta" :records="people" required :error="form.errors.owner_id" />
        <BaseInput v-model="form.decide_by" label="Decidir até" type="date" :min="today" required :error="form.errors.decide_by" />
        <BaseTextarea v-model="form.note" label="Motivo da alteração" required maxlength="4000" :error="form.errors.note" />
      </template>
      <p v-else class="ds-field-hint">A avaliação fica prevista até {{ formatDate(nextWeek) }}. Poderá acompanhar a decisão no registo.</p>
    </template>
  </FormPanel>
</template>
