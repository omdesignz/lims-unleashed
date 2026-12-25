<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import { exact, showLimits, showValue, writeReadings } from '@/Support/methodValidation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ study: Object, unit: String })
</script>

<template>
  <div class="grid min-w-0 gap-3 text-sm wrap-anywhere">
    <p v-if="study.restricted" class="pl-banner">Algumas evidências e leituras exigem permissão para consultar as fontes.</p>
    <div v-if="study.material" class="grid min-w-0 gap-1">
      <h4 class="pl-k">Material de referência</h4>
      <a :href="study.material.url" target="_blank" rel="noopener" class="ds-link w-fit">
        {{ study.material.certificate.number }} · v{{ study.material.certificate.version }} · {{ study.material.certificate.producer }}
        <ArrowUpRight aria-hidden="true" class="inline size-3.5" />
      </a>
      <p v-if="study.material.property">
        {{ study.material.property.name }} · {{ exact(study.material.property.value) }} {{ study.material.property.unit }}
        <template v-if="study.material.factor"> · U = {{ exact(study.material.property.uncertainty) }} {{ study.material.property.unit }} · k = {{ exact(study.material.factor) }}</template>
      </p>
      <Link :href="study.material.usage_url" class="ds-link w-fit">Consumo #{{ study.material.id }} · Lote {{ study.material.lot }} · {{ exact(+study.material.quantity) }} {{ study.material.unit }}</Link>
    </div>
    <div v-if="study.controls.length" class="grid min-w-0 gap-2">
      <h4 class="pl-k">Controlo interno · {{ study.from_controls ? 'Leituras importadas' : 'Evidência associada' }}</h4>
      <div v-for="control in study.controls" :key="control.id" class="flex flex-wrap gap-x-3 gap-y-1">
        <Link :href="control.url" class="ds-link">{{ control.code || control.name }}</Link>
        <span>{{ [control.date && formatDate(control.date), control.decision === 'released' ? 'Libertado' : 'Tendência'].filter(Boolean).join(' · ') }}</span>
        <span>{{ control.results.map(item => item.value + ' ' + (item.unit || '')).join(' · ') }}</span>
        <strong v-if="control.changed" class="text-[var(--pl-bad)]">Rever decisão</strong>
      </div>
    </div>
    <details v-if="study.readings?.length && !study.restricted">
      <summary class="cursor-pointer font-medium">Leituras registadas ({{ study.result.figures.count || study.readings.flat().length }})</summary>
      <pre class="mt-2 max-h-56 overflow-y-auto bg-[var(--pl-layer)] p-3 text-sm whitespace-pre-wrap wrap-anywhere">{{ writeReadings(study.readings) }}</pre>
    </details>
    <details v-if="study.previous.length">
      <summary class="cursor-pointer font-medium">Resultados anteriores ({{ study.previous.length }})</summary>
      <ol class="divide-y divide-[var(--pl-line)]">
        <li v-for="prior in study.previous" :key="prior.id" class="grid gap-1 py-3">
          <strong>{{ [prior.version ? 'Plano v' + prior.version : 'Registo anterior', prior.date && formatDate(prior.date), prior.name].filter(Boolean).join(' · ') }}</strong>
          <p v-if="showLimits(prior, prior.unit || unit) || prior.criterion">{{ [showLimits(prior, prior.unit || unit), prior.criterion].filter(Boolean).join(' · ') }}</p>
          <p v-if="prior.restricted" class="text-[var(--pl-muted)]">Leituras reservadas</p>
          <p>{{ prior.result.value != null ? showValue(prior, prior.result, prior.unit || unit) + ' · ' : '' }}{{ prior.result.meets == null ? 'Incompleto' : prior.result.meets ? 'Cumpria' : 'Não cumpria' }}</p>
          <a v-for="source in prior.links" :key="source.url" :href="source.url" class="ds-link w-fit" target="_blank" rel="noopener">{{ source.label }}</a>
          <p v-if="prior.notes">{{ prior.notes }}</p>
          <pre v-if="prior.readings?.length" class="max-h-40 overflow-y-auto text-xs whitespace-pre-wrap wrap-anywhere">{{ writeReadings(prior.readings) }}</pre>
          <p class="text-[var(--pl-muted)]">Motivo da substituição · {{ prior.reason }}</p>
        </li>
      </ol>
    </details>
  </div>
</template>
