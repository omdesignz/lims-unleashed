<script setup>
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import SlideOver from '@/Components/slide-over.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import PendingReagentSources from '@/Components/vap-inventory/PendingReagentSources.vue'
import ReagentLotPicker from '@/Components/vap-inventory/ReagentLotPicker.vue'
import UsageEquipment from '@/Components/vap-inventory/UsageEquipment.vue'
import { balanceAfter, lotProblem, previousControlUse } from '@/Support/reagentPreparation.mjs'
import { withUnit } from '@/Support/inventory.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  gate: { type: Object, required: true },
  sample: { type: Object, required: true },
})
const emit = defineEmits(['recorded'])
const panel = computed(() => props.gate.reagents)
const opened = ref(false)
const source = ref(null)
const form = useForm(() => ({
  context_lab_id: panel.value?.lab ?? null,
  revision: props.gate.revision,
  used_on: panel.value?.today ?? '',
  batch_id: null, material_certificate_id: null,
  quantity: '',
  purpose: '',
  equipment_id: '',
}))
const balance = computed(() => balanceAfter(form.quantity, source.value?.quantity))
const previous = computed(() => previousControlUse(panel.value?.uses, source.value?.id, form.used_on, source.value?.unit))
const ready = computed(() => source.value && !lotProblem(source.value, form.used_on) && !balance.value.error
  && form.purpose.trim().length >= 3 && form.used_on && form.used_on <= panel.value.today
  && (!panel.value.received || form.used_on >= panel.value.received) && !form.errors.revision && !form.errors.context_lab_id)
function open() {
  form.resetAndClearErrors()
  source.value = null
  opened.value = true
}
function submit() {
  if (!ready.value || form.processing) return
  form.batch_id = source.value.id
  form.material_certificate_id = source.value.certificate?.id ?? null
  form.post(route('vap-inventory.reagents.quality', props.sample.id), {
    preserveScroll: true,
    onSuccess: () => {
      opened.value = false
      emit('recorded')
    },
  })
}
</script>

<template>
  <div v-if="panel && (panel.can_record || panel.uses.length)" class="grid min-w-0 gap-2 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="font-medium">Reagentes e materiais de referência</h3>
      <button v-if="panel.can_record" type="button" class="ds-button ds-button-ghost" @click="open">
        <Plus aria-hidden="true" /> Registar utilização
      </button>
    </div>
    <PendingReagentSources v-if="panel.pendingSources.length" :lots="panel.pendingSources" />
    <ul v-if="panel.uses.length" class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
      <li v-for="use in panel.uses" :key="use.id" class="grid min-w-0 gap-1 py-3 wrap-anywhere">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <Link class="ds-link" :href="route('vap-inventory.lots.show', use.batch)">{{ use.name }} · {{ use.number }}</Link>
          <StatusChip v-if="use.reversed" tone="done">Revertido</StatusChip>
          <StatusChip v-else-if="use.pending" tone="bad">Em avaliação</StatusChip>
          <StatusChip v-else-if="use.impact" tone="wait">Com ocorrência</StatusChip>
        </div>
        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
          <Link class="ds-link pl-num" :href="route('vap-inventory.reagents.consumption.show', use.id)">Consumo #{{ use.id }} · {{ withUnit(use.quantity, use.unit) }}</Link>
          <span class="text-xs text-[var(--pl-muted)]">{{ formatDate(use.date) }} · {{ use.operator }}</span>
        </div>
        <p v-if="use.certificate" class="text-xs pl-muted">Certificado · <Link :href="use.certificate.url" class="ds-link">{{ use.certificate.number }} · v{{ use.certificate.version }}</Link> · {{ use.certificate.producer }}
          <StatusChip v-if="use.certificate.withdrawn" tone="bad">Retirado</StatusChip>
        </p>
        <p>{{ use.purpose }}</p>
        <p v-if="use.expiry" class="text-xs text-[var(--pl-muted)]">Validade no registo · {{ formatDate(use.expiry) }}</p>
      </li>
    </ul>
    <SlideOver v-if="opened" title="Registar utilização" :description="sample.code || sample.name" size="narrow" :disabled="form.processing" @closed="opened = false">
      <template #content>
        <form id="quality-reagent" class="grid min-w-0 gap-5 p-5 sm:p-7" @submit.prevent="submit">
          <p v-if="gate.current_decision" class="pl-banner pl-banner-warn text-sm">A nova evidência exige a revisão da decisão anterior.</p>
          <DateTimePicker v-model="form.used_on" label="Data de utilização" :min="panel.received" :max="panel.today" required :error="form.errors.used_on" />
          <ReagentLotPicker v-model="source" label="Reagente ou material de referência" quality :lab="panel.lab" :date="form.used_on"
            :error="form.errors.batch_id" @update:model-value="form.clearErrors('batch_id', 'quantity_used')" />
          <BaseInput v-model="form.quantity" :label="'Quantidade usada' + (source ? ' · ' + source.unit : '')" inputmode="decimal" maxlength="19" required
            :error="form.errors.quantity || form.errors.quantity_used || (form.quantity && balance.error)"
            :hint="source && balance.remaining ? 'Após o consumo ficam ' + balance.remaining + ' ' + source.unit + ' no lote.' : ''" />
          <p v-if="previous" role="status" class="pl-banner pl-banner-warn text-sm">{{ previous }}</p>
          <UsageEquipment v-model="form.equipment_id" :options="panel.equipment" :error="form.errors.equipment_id" />
          <BaseTextarea v-model="form.purpose" label="Finalidade no controlo" minlength="3" maxlength="500" required :rows="3" :error="form.errors.purpose" />
          <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors)[0] }}</p>
          <p class="text-sm text-[var(--pl-muted)]">O registo desconta a quantidade no inventário e associa o movimento à ficha de controlo.</p>
        </form>
      </template>
      <template #action_buttons>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="opened = false">Cancelar</button>
          <button type="submit" form="quality-reagent" class="ds-button ds-button-primary" :disabled="form.processing || !ready">
            {{ form.processing ? 'A registar…' : 'Confirmar consumo' }}
          </button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
