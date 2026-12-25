<script setup>
import { Link } from '@inertiajs/vue3'
import { figure, plain, statement } from '@/Support/uncertainty.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ counts: [Object, Array], budgetId: { type: Number, required: true }, versions: { type: Array, required: true } })
</script>

<template>
  <section v-if="versions.length" class="pl-panel min-w-0" aria-labelledby="versions-title">
    <header class="pl-panel-head"><h2 id="versions-title" class="pl-k">Versões aprovadas</h2></header>
    <details v-for="version in versions" :key="version.version" class="border-t border-[var(--pl-line)] px-5 py-4 text-sm">
      <summary class="cursor-pointer">
        <strong>v{{ version.version }} · {{ statement(version.result, version.scope.unit, version.scope.expression) }}</strong>
        <span class="ml-2 text-[var(--pl-muted)]">{{ formatDate(version.at) }} · {{ version.by }}</span>
      </summary>
      <div class="mt-4 grid min-w-0 gap-4 wrap-anywhere">
        <div class="grid gap-1">
          <h3 class="font-semibold">{{ version.scope.title }}</h3>
          <p>{{ [version.scope.method, version.scope.matrix, version.scope.level != null && 'Nível ' + plain(version.scope.level) + ' ' + (version.scope.unit || '')].filter(Boolean).join(' · ') }}</p>
          <p v-if="version.scope.range_min != null || version.scope.range_max != null">Intervalo de {{ plain(version.scope.range_min) || '−∞' }} a {{ plain(version.scope.range_max) || '+∞' }} {{ version.scope.unit }}</p>
          <p>k = {{ plain(version.result.coverage_factor) }} · Rever até {{ formatDate(version.due) }}</p>
          <p v-if="version.result.combined != null">Incerteza-padrão combinada · {{ figure(version.result.combined) }} {{ version.result.basis === 'relative' ? '%' : version.scope.unit }}</p>
          <p v-if="version.scope.factor_reason">{{ version.scope.factor_reason }}</p>
        </div>
        <Link v-if="counts?.[version.version]" class="ds-link w-fit" :href="route('analysis.data-exports.index', { view: 'audit', budget_id: budgetId, budget_version: version.version })">Ver resultados desta versão ({{ counts[version.version] }})</Link>
        <a class="ds-link w-fit" :href="route('uncertainty-budgets.pdf', { budget: budgetId, version: version.version })">Descarregar PDF da versão {{ version.version }}</a>
        <ul class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
          <li v-for="source in version.sources.filter(item => item.is_active)" :key="source.id" class="flex flex-wrap justify-between gap-2 py-2">
            <div class="min-w-0 flex-1">
              <strong>{{ source.title }}</strong>
              <p class="text-[var(--pl-muted)]">{{ source.evidence || source.estimation_method }}</p>
              <p v-if="source.input_unit && source.output_unit && source.input_unit !== source.output_unit" class="pl-num text-xs">c = {{ plain(source.sensitivity) }} {{ source.output_unit }}/{{ source.input_unit }}</p>
              <p v-if="source.replicates" class="pl-num text-xs">{{ source.replicates.map(plain).join(' · ') }} ({{ source.readings_per_result }} por resultado)</p>
            </div>
            <span class="pl-num">{{ plain(source.value) }} {{ source.is_relative ? '%' : source.input_unit || version.scope.unit }} → u = {{ figure(source.component?.contribution) }} {{ version.result.basis === 'relative' ? '%' : version.scope.unit }}</span>
          </li>
        </ul>
        <div class="grid gap-1 whitespace-pre-line">
          <h3 class="font-semibold">Submissão · {{ version.submission.by }} · {{ formatDate(version.submission.at) }}</h3>
          <p>{{ version.submission.conclusion }}</p>
          <p v-if="version.submission.basis">Estimativas · {{ version.submission.basis }}</p>
          <p v-if="version.submission.exception_reason" class="text-[var(--pl-warn)]">Utilização limitada · {{ version.submission.exception_reason }}</p>
        </div>
        <div class="grid gap-1">
          <h3 class="font-semibold">Decisão · {{ version.by }}</h3>
          <p class="whitespace-pre-line">{{ version.note }}</p>
          <p v-if="version.approved_by_submitter" class="text-xs text-[var(--pl-muted)]">A mesma pessoa submeteu e aprovou esta versão por ser a única com autorização e acesso às evidências.</p>
        </div>
      </div>
    </details>
  </section>
</template>
