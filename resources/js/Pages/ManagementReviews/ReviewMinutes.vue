<script setup>
import { computed } from 'vue'
import { FilePenLine, Plus } from '@lucide/vue'
import { decisionLines } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  review: { type: Object, required: true }, briefing: { type: Object, required: true },
  commitments: { type: Array, required: true }, categories: { type: Object, required: true }, writable: Boolean,
})
const emit = defineEmits(['edit', 'decide', 'open'])
const decisions = computed(() => props.briefing.commitments ?? props.commitments.filter(item => item.state !== 'withdrawn'))
const lines = computed(() => decisionLines(props.review.decisions))
</script>

<template>
  <div class="grid min-w-0 content-start gap-5">
    <section class="pl-panel min-w-0" aria-labelledby="review-minutes">
      <header class="pl-panel-head flex-wrap">
        <h2 id="review-minutes" class="font-semibold">Acta da reunião</h2>
        <button v-if="writable" type="button" class="ds-button ds-button-secondary" @click="emit('edit')"><FilePenLine aria-hidden="true" /> {{ review.summary ? 'Editar acta' : 'Redigir acta' }}</button>
      </header>
      <dl class="grid divide-y divide-[var(--pl-line)] text-sm">
        <div v-for="[title, value] in [['Conclusão', review.summary], ['Deliberações', lines], ['Riscos e oportunidades', review.risks_and_opportunities], ['Melhorias e recursos', review.improvements]]" :key="title" class="grid min-w-0 gap-2 p-4 sm:grid-cols-[10rem_minmax(0,1fr)]">
          <dt class="font-semibold">{{ title }}</dt>
          <dd class="min-w-0 leading-6 wrap-anywhere">
            <ol v-if="Array.isArray(value) && value.length" class="list-decimal space-y-1 pl-4"><li v-for="(line, index) in value" :key="index">{{ line }}</li></ol>
            <p v-else-if="!Array.isArray(value) && value" class="whitespace-pre-line">{{ value }}</p>
            <span v-else class="text-[var(--pl-muted)]">{{ Array.isArray(value) && decisions.length ? 'Consulte as decisões com seguimento.' : 'Sem registo.' }}</span>
          </dd>
        </div>
      </dl>
    </section>
    <section class="pl-panel min-w-0" aria-labelledby="review-proposals">
      <header class="pl-panel-head flex-wrap">
        <h2 id="review-proposals" class="font-semibold">Decisões com seguimento · {{ decisions.length }}</h2>
        <button v-if="writable" type="button" class="ds-button ds-button-secondary" @click="emit('decide')"><Plus aria-hidden="true" /> Propor decisão</button>
      </header>
      <ol v-if="decisions.length" class="divide-y divide-[var(--pl-line)] text-sm">
        <li v-for="item in decisions" :key="item.id" class="grid min-w-0 gap-2 p-4">
          <button type="button" class="ds-link justify-self-start text-left wrap-anywhere" @click="emit('open', item.id)">{{ item.reference }} · {{ categories[item.category] }}</button>
          <strong class="whitespace-pre-line wrap-anywhere">{{ item.decision }}</strong>
          <p v-if="item.source" class="text-xs leading-5 text-[var(--pl-muted)] wrap-anywhere">Origem · {{ item.source.reference }} · {{ item.source.state }}<span v-if="item.await_resolution"> · Requer fecho na origem</span><span class="block">{{ item.source.title }}</span></p>
          <p class="whitespace-pre-line wrap-anywhere">Critério · {{ item.criterion }}</p>
          <p class="text-xs text-[var(--pl-muted)]">{{ item.owner }} · Execução até {{ formatDate(item.due_on) }} · Verificação até {{ formatDate(item.verify_on) }}</p>
        </li>
      </ol>
      <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Não há decisões com seguimento nesta acta.</p>
    </section>
    <p v-if="briefing.frozen" class="text-xs leading-5 text-[var(--pl-muted)]">Acta preparada por {{ briefing.prepared_by }} em {{ formatDate(briefing.captured_at, true) }}. As alterações posteriores aos prazos e às responsabilidades aparecem no histórico das decisões.</p>
  </div>
</template>
