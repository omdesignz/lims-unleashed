<script setup>
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'
import { figure } from '@/Support/controlCharts.mjs'

/** What was done about a point, and whether it counts. The value itself never changes. */
const props = defineProps({
  chart: { type: Object, required: true },
  point: { type: Object, required: true },
  canEdit: Boolean,
})
const emit = defineEmits(['close'])
const form = useForm({ excluded: props.point.excluded, exclusion_reason: props.point.exclusion_reason ?? '', corrective_action: props.point.corrective_action ?? '' })
const submit = () => form.put(route('control-charts.points.update', [props.chart.id, props.point.id]), { preserveScroll: true, onSuccess: () => emit('close') })
</script>

<template>
  <SlideOver size="narrow" :title="`Ponto ${point.sequence}`" :description="`${figure(point.value)}${chart.unit ? ` ${chart.unit}` : ''}, ${point.measured_at}`" :disabled="form.processing" @closed="$emit('close')">
    <template #content>
      <form id="control-point-review" class="grid gap-6 px-6 py-5" @submit.prevent="submit">
        <p v-if="point.rule_labels.length" class="pl-banner pl-banner-bad p-4 text-sm">{{ point.rule_labels.join(' ') }}</p>
        <dl class="pl-facts">
          <div v-if="chart.is_range" class="pl-fact"><dt>Réplicas</dt><dd class="pl-num">{{ figure(point.replicate_a) }} e {{ figure(point.replicate_b) }}</dd></div>
          <div class="pl-fact"><dt>Corrida</dt><dd>{{ point.run_reference || '—' }}</dd></div>
          <div class="pl-fact"><dt>Registado por</dt><dd>{{ point.recorded_by || '—' }}</dd></div>
          <div v-if="point.notes" class="pl-fact"><dt>Notas</dt><dd>{{ point.notes }}</dd></div>
        </dl>
        <BaseTextarea v-model="form.corrective_action" label="Acção tomada" :rows="5" :error="form.errors.corrective_action" :disabled="!canEdit" placeholder="Causa encontrada, correcção, resultados da corrida retidos ou repetidos." />
        <label class="flex items-start gap-3 text-sm">
          <CheckboxInput v-model="form.excluded" class="mt-1" :disabled="!canEdit" />
          <span><strong class="block">Excluir o ponto</strong><span class="text-[var(--pl-muted)]">Por erro de registo ou causa identificada. O valor fica à vista, fora das regras e dos cálculos.</span></span>
        </label>
        <BaseTextarea v-if="form.excluded" v-model="form.exclusion_reason" label="Motivo da exclusão" :rows="3" :error="form.errors.exclusion_reason" :disabled="!canEdit" />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="$emit('close')">{{ canEdit ? 'Cancelar' : 'Fechar' }}</button>
        <button v-if="canEdit" type="submit" form="control-point-review" class="ds-button ds-button-primary" :disabled="form.processing">Guardar</button>
      </div>
    </template>
  </SlideOver>
</template>
