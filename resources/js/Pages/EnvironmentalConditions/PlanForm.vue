<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { usePermission } from '@/Composables/usePermissions'
import { frequency, instrumentOption, limitInputs, monitorPlanPayload, place, planProblem } from '@/Support/environment.mjs'
import InstrumentPicker from './InstrumentPicker.vue'
import LimitFields from './LimitFields.vue'

const props = defineProps({
  plan: { type: Object, default: null },
  seed: { type: Object, default: null },
  operation: { type: String, default: 'configure' },
  team: { type: Array, required: true },
  contextLabId: { type: Number, required: true },
})
const emit = defineEmits(['closed', 'saved'])
const { hasPermission } = usePermission()
const selected = props.plan ?? props.seed
const period = frequency(props.plan?.interval_minutes ?? 1440)
const configuring = props.operation === 'configure'
const title = { configure: props.plan ? 'Rever plano de monitorização' : 'Novo ponto de monitorização', pause: 'Suspender ponto', resume: 'Retomar monitorização' }[props.operation]
const form = useForm({
  area: selected?.area ?? '', location: selected?.location ?? '', owner_id: props.plan?.owner_id ?? '',
  instrument: instrumentOption(props.plan?.equipment), interval: period.count, unit: period.unit,
  instructions: props.plan?.instructions ?? '', reason: '', ...limitInputs(selected?.limits),
})
const general = computed(() => Object.keys(form.errors).filter(key => ['revision', 'context_lab_id', 'history', 'operation', 'equipment_revision'].includes(key) || !configuring))
function submit() {
  form.clearErrors()
  if (configuring) {
    const issue = planProblem(form)
    if (issue) form.setError('limits', issue)
    if (!form.owner_id) form.setError('owner_id', 'Escolha o responsável pelo ponto.')
    if (form.instrument && !form.instrument.ready) form.setError('equipment_id', 'Escolha um instrumento disponível.')
    if (form.hasErrors) return
  }
  form.transform(data => monitorPlanPayload(data, props.plan, props.operation, props.contextLabId))
  const options = { preserveScroll: true, onSuccess: () => emit('saved') }
  if (props.plan) form.put(route('environmental-conditions.plans.update', props.plan.id), options)
  else form.post(route('environmental-conditions.plans.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="title" :general="general" :description="plan ? place(plan) + ' · Versão ' + plan.version : 'O laboratório define as medições, os limites e a frequência de cada ponto.'"
    :save="configuring ? (plan ? 'Guardar nova versão' : 'Criar ponto') : title" @submit="submit" @closed="emit('closed')">
    <template v-if="configuring">
      <div v-if="!plan" class="grid gap-4 sm:grid-cols-2">
        <BaseInput v-model="form.area" label="Área" required maxlength="255" autocomplete="off" :error="form.errors.area" />
        <BaseInput v-model="form.location" label="Ponto ou localização" maxlength="255" :error="form.errors.location" />
      </div>
      <p v-else class="pl-banner text-sm">As novas condições aplicam-se à próxima leitura. As leituras anteriores mantêm os limites originais.</p>
      <BaseSelect v-model="form.owner_id" label="Responsável pelo ponto" placeholder="Escolher pessoa" :error="form.errors.owner_id" required>
        <option v-for="member in team" :key="member.id" :value="member.id">{{ member.name }}</option>
      </BaseSelect>
      <div class="grid min-w-0 grid-cols-2 items-start gap-3">
        <BaseInput v-model="form.interval" type="number" label="Medir a cada" required min="1" step="1" :max="Math.floor(525600 / form.unit)" :error="form.errors.interval_minutes" />
        <BaseSelect v-model="form.unit" label="Unidade de tempo" required>
          <option :value="1">Minutos</option>
          <option :value="60">Horas</option>
          <option :value="1440">Dias</option>
        </BaseSelect>
      </div>
      <InstrumentPicker v-if="hasPermission('view_iequipments')" v-model="form.instrument" :disabled="form.processing" :error="form.errors.equipment_id" @update:model-value="form.clearErrors('equipment_id')" />
      <fieldset class="min-w-0 space-y-3 border-t border-[var(--pl-line)] pt-4">
        <h3 class="pl-d3">Limites de controlo</h3>
        <p v-if="form.errors.limits" class="ds-field-error" role="alert">{{ form.errors.limits }}</p>
        <LimitFields :form="form" />
      </fieldset>
      <BaseTextarea v-model="form.instructions" label="Instruções para a leitura" hint="Aparecem ao registar uma medição neste ponto." :rows="2" maxlength="3000" :error="form.errors.instructions" />
    </template>
    <p v-else class="pl-banner pl-banner-warn text-sm">
      {{ operation === 'pause' ? 'O ponto deixará de pedir leituras. Os desvios em aberto continuam a exigir seguimento.' : 'Uma nova leitura será pedida assim que o ponto for reactivado.' }}
    </p>
    <BaseTextarea v-if="plan" v-model="form.reason" label="Motivo da alteração" required :rows="2" maxlength="1000" :error="form.errors.reason" />
  </FormPanel>
</template>
