<script setup>
import { computed } from 'vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import { failing, historyText, limitsText, trendOf, unusual } from '@/Support/certificates.mjs'
import { counted } from '@/Utils/presentation.mjs'

/** The results behind a certificate, each beside its limit and what the same product gave before. */
const props = defineProps({
  results: { type: Array, required: true },
  approved: { type: Number, default: 0 },
})
const odd = computed(() => unusual(props.results).length)
const out = computed(() => failing(props.results).length)
</script>

<template>
  <section class="pl-panel" aria-labelledby="release-title">
    <div class="pl-panel-head flex-wrap">
      <h2 id="release-title" class="pl-k">Resultados</h2>
      <span class="flex flex-wrap gap-2">
        <StatusChip v-if="out" tone="bad">{{ counted(out, 'fora do limite', 'fora do limite') }}</StatusChip>
        <StatusChip v-if="odd" tone="wait">{{ counted(odd, 'fora do habitual', 'fora do habitual') }}</StatusChip>
        <StatusChip :tone="approved === results.length && results.length ? 'ok' : 'wait'">{{ approved }} de {{ results.length }} {{ results.length === 1 ? 'aprovado' : 'aprovados' }}</StatusChip>
      </span>
    </div>
    <DataTable v-if="results.length">
      <thead><tr><th scope="col">Parâmetro</th><th scope="col">Resultado</th><th scope="col">Limite</th><th scope="col">Boletins anteriores</th></tr></thead>
      <tbody>
        <tr v-for="result in results" :key="result.id">
          <td><span class="font-medium">{{ result.parameter || `Resultado #${result.id}` }}</span><span v-if="result.method" class="block text-xs text-[var(--pl-muted)]">{{ result.method }}</span></td>
          <td>
            <span class="pl-num">{{ result.value ?? '—' }}<template v-if="result.uncertainty"> ± {{ result.uncertainty }}</template></span><span v-if="result.unit" class="ml-1 text-[var(--pl-muted)]">{{ result.unit }}</span>
            <span v-if="!result.approved?.at" class="block text-xs text-[var(--pl-muted)]">{{ result.verified?.at ? 'Por aprovar' : result.inserted?.at ? 'Por verificar' : 'Por inserir' }}</span>
          </td>
          <td><span v-if="limitsText(result)" class="pl-num">{{ limitsText(result) }}</span><span v-else class="text-[var(--pl-muted)]">Sem limite</span><span v-if="result.conforms !== null" class="block text-xs" :class="result.conforms ? 'text-[var(--pl-ok)]' : 'font-semibold text-[var(--pl-bad)]'">{{ result.conforms ? 'Conforme' : 'Não conforme' }}</span></td>
          <td>
            <span class="flex items-center gap-3">
              <Sparkline v-if="trendOf(result).length > 2" class="w-20 shrink-0" :values="trendOf(result)" :min="result.history.usual?.low ?? null" :max="result.history.usual?.high ?? null" :label="`${result.parameter}: ${trendOf(result).join('; ')}`" />
              <span class="text-xs" :class="result.history?.unusual ? 'font-semibold text-[var(--pl-warn)]' : 'text-[var(--pl-muted)]'"><template v-if="result.history?.unusual">Fora do habitual. </template>{{ historyText(result.history) }}</span>
            </span>
          </td>
        </tr>
      </tbody>
    </DataTable>
    <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Este boletim ainda não tem resultados registados.</p>
  </section>
</template>
