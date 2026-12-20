<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { formatMeasure, formatRange, formatTolerance } from '@/Support/calibrationJobs.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

/** Which instrument is on the bench and what was agreed about it. */
const props = defineProps({ job: { type: Object, required: true }, instrument: { type: Object, required: true }, procedure: { type: Object, required: true }, wide: Boolean })

const facts = computed(() => [
  ['Instrumento', [props.instrument.manufacturer, props.instrument.model].filter(Boolean).join(' ') || props.instrument.name],
  ['N.º de série', props.instrument.serial_number],
  ['Código do cliente', props.instrument.customer_tag],
  ['Gama', formatRange(props.instrument)],
  ['Resolução', props.instrument.resolution ? `${formatMeasure(props.instrument.resolution)} ${props.instrument.unit}` : null],
  ['Tolerância', formatTolerance(props.instrument.tolerance, props.instrument.unit) ?? formatTolerance(props.procedure.configuration.tolerance, props.instrument.unit) ?? 'Por definir'],
  ['Cliente', props.job.customer ?? 'Equipamento próprio'],
  ['Referência', props.job.customer_reference],
  ['Entregar até', props.job.due_at && formatDate(props.job.due_at)],
  ['Técnico', props.job.technician],
  ['Local', props.job.site === 'customer' ? props.job.site_address : null],
].filter(([, value]) => value))
</script>

<template>
  <section class="pl-panel" aria-labelledby="job-facts">
    <div class="pl-panel-head"><h2 id="job-facts" class="font-semibold">Instrumento e ordem</h2><Link :href="route('calibration.instruments.show', instrument.id)" class="text-sm text-[var(--pl-accent-text)]">Histórico</Link></div>
    <dl class="pl-facts" :class="{ 'pl-facts-2': wide }"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
    <p v-if="job.condition_notes" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm leading-6">{{ job.condition_notes }}</p>
  </section>
</template>
