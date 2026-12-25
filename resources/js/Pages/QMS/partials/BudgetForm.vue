<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { plain, profileScope } from '@/Support/uncertainty.mjs'

/** What is being measured, at what level, and how its uncertainty is reported. */
const props = defineProps({
  budget: { type: Object, required: true },
  originStudy: Number,
  labId: { type: Number, required: true },
  parameters: { type: Array, default: () => [] },
  expressions: { type: Object, required: true },
})
const emit = defineEmits(['closed'])
const given = props.budget
const form = useForm({
  title: given.title ?? '', parameter_id: given.parameter_id ?? null, method: given.method ?? '', matrix: given.matrix ?? '', unit: given.unit ?? '',
  level: plain(given.level), range_min: plain(given.range_min), range_max: plain(given.range_max), expression: given.expression ?? 'absolute',
  factor_mode: given.fixed_factor != null ? 'fixed' : 'automatic', fixed_factor: plain(given.fixed_factor), factor_reason: given.factor_reason ?? '',
  target_uncertainty: plain(given.target_uncertainty), review_due_at: given.review_due_at ?? '', notes: given.notes ?? '',
})
const unit = computed(() => (form.expression === 'relative' ? '%' : form.unit))
const profiles = ref([])
const loading = ref(false)
const failed = ref(false)
const selected = ref(null)
const profile = computed(() => profiles.value.find(item => item.id === selected.value))
onMounted(() => {
  watch(() => form.parameter_id, async (id, _, onCleanup) => {
    selected.value = null
    profiles.value = []
    failed.value = false
    loading.value = !!id
    if (!id) return
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    try {
      const response = await fetch(route('uncertainty-budgets.profiles', { parameter: id, context_lab_id: props.labId }), { signal: controller.signal, headers: { Accept: 'application/json' } })
      if (!response.ok) throw new Error()
      const items = await response.json()
      if (controller.signal.aborted) return
      profiles.value = items
      if (items.length === 1) selected.value = items[0].id
    } catch (error) {
      if (!controller.signal.aborted) failed.value = true
    } finally {
      if (!controller.signal.aborted) loading.value = false
    }
  }, { immediate: true })
})
function useProfile() {
  Object.assign(form, profileScope(profile.value, form))
}
function parameterPicked(id) {
  form.parameter_id = id
  if (!form.title) form.title = props.parameters.find(parameter => parameter.id === id)?.name ?? ''
}
function submit() {
  form.transform(({ factor_mode, ...data }) => ({ ...data,
    ...(factor_mode === 'automatic' && { fixed_factor: null, factor_reason: null }),
    context_lab_id: props.labId, ...(given.id && { revision: given.revision }), ...(props.originStudy && { origin_study: props.originStudy }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('uncertainty-budgets.update', given.id), options)
  else form.post(route('uncertainty-budgets.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :general="['revision', 'context_lab_id', 'history', 'workflow', 'origin_study']" :title="budget.id ? 'Editar orçamento' : 'Novo orçamento'" :save="budget.id ? 'Guardar' : 'Abrir orçamento'" :description="budget.status === 'approved' ? 'As alterações ao âmbito ou ao cálculo abrem uma revisão. A versão anterior mantém o âmbito aprovado.' : ''" @submit="submit" @closed="$emit('closed')">
    <div class="pl-form-grid">
      <RecordSelect :model-value="form.parameter_id" class="pl-span-2" :records="parameters" label="Parâmetro" :error="form.errors.parameter_id" @update:model-value="parameterPicked" />
      <BaseInput v-model="form.title" class="pl-span-2" label="Grandeza medida" placeholder="Ex. Espessura de placas de vidro" :error="form.errors.title" maxlength="200" required />
      <p v-if="loading" role="status" class="pl-span-2 text-sm text-[var(--pl-muted)]">A procurar perfis…</p>
      <p v-else-if="failed" role="alert" class="pl-span-2 text-sm text-[var(--pl-warn)]">Perfis indisponíveis. Pode preencher o âmbito manualmente.</p>
      <div v-else-if="profiles.length" class="pl-span-2 grid gap-2 border-l-2 border-[var(--pl-accent)] bg-[var(--pl-layer)] p-3 text-sm">
        <RecordSelect v-if="profiles.length > 1" v-model="selected" :records="profiles" label="Preencher a partir de um perfil" />
        <p v-else class="font-medium">{{ profile.code }} · {{ profile.name }}</p>
        <template v-if="profile">
          <p class="wrap-anywhere text-[var(--pl-muted)]">{{ [...profile.methods, profile.unit, profile.factor && 'k do perfil = ' + plain(profile.factor)].filter(Boolean).join(' · ') }}</p>
          <div class="flex flex-wrap gap-x-3 gap-y-1">
            <button type="button" class="ds-link" @click="useProfile">Usar dados do perfil</button>
            <button v-for="matrix in profile.matrices" :key="matrix.code || matrix.description" type="button" class="ds-link" @click="form.matrix = matrix.code || matrix.description">Usar matriz {{ matrix.code || matrix.description }}</button>
          </div>
        </template>
      </div>
      <BaseInput v-model="form.method" label="Método" placeholder="Código do método ou procedimento" :error="form.errors.method" maxlength="200" />
      <BaseInput v-model="form.matrix" label="Matriz" :error="form.errors.matrix" maxlength="120" />
      <BaseInput v-model="form.unit" label="Unidade" placeholder="Ex. mm" :error="form.errors.unit" maxlength="30" />
      <BaseInput v-model="form.level" label="Nível do cálculo" inputmode="decimal" placeholder="Valor representativo" :error="form.errors.level" />
      <p class="pl-span-2 text-xs leading-relaxed text-[var(--pl-muted)]">Para usar no relatório, o parâmetro e a unidade têm de coincidir com o pedido. O método e a matriz só limitam a aplicação se forem preenchidos. Indique o nível se combinar percentagens e valores absolutos.</p>
    </div>
    <fieldset>
      <legend class="ds-field-label mb-2">Como se declara a incerteza</legend>
      <div class="pl-choices">
        <label v-for="(label, value) in expressions" :key="value" class="pl-choice"><RadioInput v-model="form.expression" name="expression" :value="value" /><span><strong>{{ label }}</strong><small>{{ value === 'absolute' ? 'O mesmo valor em todo o intervalo, como ± 0,2 mg/L.' : 'Cresce com o resultado, como ± 8 %.' }}</small></span></label>
      </div>
    </fieldset>
    <div class="pl-form-grid">
      <BaseInput v-model="form.range_min" label="Aplica-se a resultados de" inputmode="decimal" :error="form.errors.range_min" />
      <BaseInput v-model="form.range_max" label="Até ao valor" inputmode="decimal" :error="form.errors.range_max" />
      <BaseInput v-model="form.target_uncertainty" :label="unit ? `Máximo admitido (${unit})` : 'Máximo admitido'" inputmode="decimal" :error="form.errors.target_uncertainty" />
      <BaseInput v-model="form.review_due_at" label="Rever até" type="date" :error="form.errors.review_due_at" />
    </div>
    <fieldset class="grid gap-3">
      <legend class="ds-field-label mb-2">Factor de expansão</legend>
      <div class="pl-choices">
        <label class="pl-choice"><RadioInput v-model="form.factor_mode" name="factor_mode" value="automatic" /><span><strong>Calcular k</strong><small>Usar os graus de liberdade efectivos para 95,45 %.</small></span></label>
        <label class="pl-choice"><RadioInput v-model="form.factor_mode" name="factor_mode" value="fixed" /><span><strong>Indicar k</strong><small>Aplicar o factor de um procedimento documentado.</small></span></label>
      </div>
      <template v-if="form.factor_mode === 'fixed'">
        <BaseInput v-model="form.fixed_factor" label="Factor k do orçamento" inputmode="decimal" required hint="De 1 a 20, com até quatro casas decimais." :error="form.errors.fixed_factor" />
        <BaseTextarea v-model="form.factor_reason" label="Origem e justificação do factor" :rows="2" required maxlength="500" :error="form.errors.factor_reason" />
      </template>
    </fieldset>
    <BaseTextarea v-model="form.notes" label="Notas" :rows="3" maxlength="5000" :error="form.errors.notes" />
  </FormPanel>
</template>
