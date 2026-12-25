<script setup>
import { ref } from 'vue'
import { Paperclip } from '@lucide/vue'
import { figure, targetLabel } from '@/Support/improvements.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ events: { type: Array, required: true } })
const expanded = ref(false)
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="mc-history">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 id="mc-history" class="pl-k">Histórico · {{ events.length }}</h2>
      <button v-if="events.length > 5" type="button" class="ds-link text-sm" :aria-expanded="expanded" @click="expanded = !expanded">
        {{ expanded ? 'Ver só os últimos cinco' : 'Ver histórico completo' }}
      </button>
    </header>
    <ol class="divide-y divide-[var(--pl-line)]">
      <li v-for="row in (expanded ? events : events.slice(0, 5))" :key="row.revision" class="grid min-w-0 gap-1 px-5 py-4 text-sm wrap-anywhere">
        <p class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
          <strong>{{ row.title }}</strong>
          <time class="text-xs text-[var(--pl-muted)]" :datetime="row.at">{{ formatDate(row.at, true) }}</time>
        </p>
        <p class="text-xs text-[var(--pl-muted)]">{{ row.by }} · {{ row.cycle ? 'Ciclo ' + row.cycle + ' · ' : '' }}Rev. {{ row.revision }}</p>
        <p v-if="row.reference">{{ row.reference }}</p>
        <p v-if="row.description" class="whitespace-pre-line">{{ row.description }}</p>
        <p v-if="row.owner || row.reviewer">{{ [row.owner, row.reviewer ? 'Verificação por ' + row.reviewer : '', row.verify_on ? formatDate(row.verify_on) : ''].filter(Boolean).join(' · ') }}</p>
        <p v-if="row.previous_owner">{{ row.previous_owner }} · {{ formatDate(row.previous_due_on) }} → {{ row.owner }} · {{ formatDate(row.due_on) }}</p>
        <p v-if="row.indicator">{{ row.indicator }} · {{ figure(row.baseline, row.unit) }} → {{ targetLabel(row) }}</p>
        <p v-if="row.metric || row.confirmation">{{ [row.metric || row.confirmation, row.reading_detail].filter(Boolean).join(' · ') }}</p>
        <p v-if="row.decide_by">Decidir até {{ formatDate(row.decide_by) }}</p>
        <details v-if="row.before && Object.keys(row.before).length" class="py-1">
          <summary class="cursor-pointer">Ver valores anteriores</summary>
          <p v-for="(value, key) in row.before" :key="key" class="mt-1 whitespace-pre-line">{{ { title: 'Título', opportunity: 'Observação', benefit: 'Benefício', owner: 'Responsável', decide_by: 'Decidir até' }[key] }} · {{ key === 'decide_by' ? formatDate(value) : value }}</p>
        </details>
        <p v-for="condition in row.conditions" :key="condition.reference" class="text-xs">
          {{ condition.reference }} · {{ condition.ready ? 'Condição cumprida' : 'Condição pendente' }} · {{ condition.state }}
        </p>
        <p v-if="row.result != null" class="font-medium">{{ row.outcome === 'effective' ? 'Eficácia confirmada' : 'Devolvida para revisão' }} · {{ figure(row.result, row.unit) }}</p>
        <p v-for="(text, index) in [row.method, row.note, row.next_steps].filter(Boolean)" :key="index" class="whitespace-pre-line">{{ text }}</p>
        <a v-for="file in row.files" :key="file.url" :href="file.url" class="ds-link inline-flex min-w-0 items-center gap-1 justify-self-start py-1">
          <Paperclip class="size-4 shrink-0" aria-hidden="true" /><span class="min-w-0">{{ file.name }}</span>
        </a>
      </li>
    </ol>
  </section>
</template>
