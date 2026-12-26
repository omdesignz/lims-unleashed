<script setup>
import { computed } from 'vue'
import { ArrowUpRight, ChartNoAxesCombined, FlaskConical } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { counted, formatDate, formatQuantity } from '@/Utils/presentation.mjs'

const props = defineProps({
  source: { type: Object, required: true },
  verifying: Boolean,
  verified: Boolean,
})
const snapshot = computed(() => props.source.snapshot)
const followUp = computed(() => props.source.follow_up)
const current = computed(() => props.source.current)
const point = computed(() => props.source.kind === 'control_point')
</script>

<template>
  <section class="pl-panel min-w-0 text-sm wrap-anywhere" aria-label="Evidência do controlo de qualidade">
    <div class="pl-panel-head flex-wrap">
      <h2 class="flex items-center gap-2 font-semibold">
        <component :is="point ? ChartNoAxesCombined : FlaskConical" class="size-4" aria-hidden="true" />
        CQ interno
      </h2>
      <div class="flex flex-wrap gap-3">
        <a v-if="source.url" :href="source.url" :target="verifying ? '_blank' : undefined" rel="noopener" class="ds-link inline-flex items-center gap-1">
          {{ point ? 'Ver ponto na carta' : 'Abrir lote' }} <ArrowUpRight class="size-4" aria-hidden="true" />
        </a>
        <a v-if="point && source.lot_url" :href="source.lot_url" :target="verifying ? '_blank' : undefined" rel="noopener" class="ds-link inline-flex items-center gap-1">
          {{ source.lot_code }} <ArrowUpRight class="size-4" aria-hidden="true" />
        </a>
      </div>
    </div>
    <div v-if="snapshot" class="space-y-2 p-4">
      <p class="text-xs text-[var(--pl-muted)]">Registo de origem na abertura</p>
      <p class="font-semibold">{{ snapshot.label }}<span v-if="snapshot.date"> · {{ snapshot.date }}</span><span v-if="snapshot.value" class="pl-num"> · {{ snapshot.value }}</span></p>
      <p v-if="snapshot.name">{{ snapshot.name }}<span v-if="snapshot.lot"> · Lote {{ snapshot.lot }}</span></p>
      <p>{{ snapshot.state }}</p>
      <details v-if="snapshot.response" class="border-l-2 border-[var(--pl-line-strong)] pl-3">
        <summary class="cursor-pointer font-medium">{{ point ? 'Resposta registada na carta' : 'Notas da decisão sobre o lote' }}</summary>
        <p class="mt-1 whitespace-pre-line">{{ snapshot.response }}</p>
        <p v-if="snapshot.response_at" class="text-xs text-[var(--pl-muted)]">{{ formatDate(snapshot.response_at, true) }}</p>
      </details>
      <div v-if="source.changes?.length" class="pl-banner pl-banner-warn space-y-1">
        <p class="font-medium">Alterações desde a abertura</p>
        <ul class="list-disc space-y-1 pl-4"><li v-for="change in source.changes" :key="change">{{ change }}</li></ul>
      </div>
      <p v-if="source.excluded || source.source_issue" class="font-medium text-[var(--pl-bad)]" role="alert">{{ source.excluded ? 'O ponto foi excluído da carta.' : '' }} {{ source.source_issue }}</p>
    </div>
    <p v-else class="p-4 text-[var(--pl-muted)]">O detalhe da origem exige acesso ao {{ point ? 'módulo de cartas de controlo' : 'lote de CQ interno' }}.</p>
    <div v-if="current" class="space-y-2 border-t border-[var(--pl-line)] p-4">
      <p class="font-medium">Estado actual do lote · {{ current.label }}</p>
      <p v-if="current.last_decision" class="text-[var(--pl-muted)]">Última decisão registada · {{ current.last_decision }}</p>
      <p v-if="current.pending > 1 || (verified && current.pending)" class="font-medium text-[var(--pl-bad)]">{{ counted(current.pending, 'desvio por verificar', 'desvios por verificar') }} neste lote.</p>
      <p>{{ current.approved }} de {{ counted(current.results, 'resultado aprovado', 'resultados aprovados') }} · {{ counted(current.missing, 'parâmetro em falta', 'parâmetros em falta') }} · {{ counted(current.counters, 'contra-análise', 'contra-análises') }}</p>
      <ul v-if="current.changes?.length" class="list-disc space-y-1 pl-4"><li v-for="change in current.changes" :key="change">{{ change }}</li></ul>
    </div>
    <div v-if="followUp" class="border-t border-[var(--pl-line)]">
      <div class="space-y-1 p-4">
        <h3 class="font-medium">Seguimento após execução · {{ formatDate(followUp.since, true) }}</h3>
        <p v-if="!followUp.count">Ainda não há novas leituras válidas nesta carta. Documente a evidência utilizada na avaliação.</p>
        <p v-else>{{ counted(followUp.count, 'nova leitura', 'novas leituras') }} · {{ followUp.attention }} a rever<span v-if="followUp.count > followUp.readings.length"> · São apresentadas {{ followUp.readings.length }}, com prioridade aos avisos.</span></p>
        <p v-if="followUp.attention" role="alert" class="font-medium text-[var(--pl-bad)]">Há novos sinais ou leituras por confirmar. Avalie se o desvio se repetiu e justifique a conclusão.</p>
      </div>
      <ul v-if="followUp.readings.length" class="divide-y divide-[var(--pl-line)] border-t border-[var(--pl-line)]">
        <li v-for="row in followUp.readings" :key="row.id">
          <a :href="row.url" :target="verifying ? '_blank' : undefined" rel="noopener" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2 hover:bg-[var(--pl-layer)]">
            <span class="ds-link">#{{ row.sequence }} · {{ row.measured_at }}</span>
            <span class="pl-num">{{ formatQuantity(row.value) }} {{ followUp.unit }}</span>
            <StatusChip :tone="row.source_issue || row.state === 'out_of_control' ? 'bad' : row.historical_signal || row.state !== 'in_control' ? 'wait' : 'ok'">
              {{ row.source_issue ? 'Origem por confirmar' : row.historical_signal ? 'Sinal anterior' : row.state_label }}
            </StatusChip>
          </a>
        </li>
      </ul>
    </div>
    <p v-if="source.lot_url" class="border-t border-[var(--pl-line)] p-4 text-[var(--pl-muted)]">
      {{ verified ? 'A eficácia foi confirmada. A decisão sobre o lote é registada separadamente no CQ interno.' : 'A libertação deste lote aguarda a verificação de eficácia. O laboratório decide sobre o lote no CQ interno.' }}
    </p>
  </section>
</template>
