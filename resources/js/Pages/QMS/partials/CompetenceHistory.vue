<script setup>
import { ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Paperclip } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ events: { type: Array, required: true }, methods: { type: Object, required: true } })
const expanded = ref(false)
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="fc-history">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 id="fc-history" class="pl-k">Histórico e evidências · {{ events.length }}</h2>
      <button v-if="events.length > 5" type="button" class="ds-link text-sm" :aria-expanded="expanded" @click="expanded = !expanded">
        {{ expanded ? 'Ver só os últimos cinco' : 'Ver histórico completo' }}
      </button>
    </header>
    <ol class="divide-y divide-[var(--pl-line)]">
      <li v-for="(row, index) in (expanded ? events : events.slice(0, 5))" :key="events.length - index" class="grid min-w-0 gap-1 px-5 py-4 text-sm wrap-anywhere">
        <p class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
          <strong>{{ row.title }}</strong>
          <time class="pl-muted text-xs" :datetime="row.at">{{ formatDate(row.at, true) }}</time>
        </p>
        <p class="pl-muted text-xs">{{ row.by }} {{ row.cycle ? '· Ciclo ' + row.cycle : '' }}</p>
        <Link v-if="row.source" :href="row.source.url" class="ds-link justify-self-start">{{ row.source.reference }}</Link>
        <p v-if="row.scheduled_on">{{ formatDate(row.scheduled_on) }} · {{ row.trainer }}</p>
        <p v-if="row.assessor">Avaliação por {{ row.assessor }} · Até {{ formatDate(row.due_on) }}</p>
        <details v-if="row.programme" class="py-1">
          <summary class="cursor-pointer">Conteúdo e critérios deste plano</summary>
          <p class="mt-1 whitespace-pre-line">{{ row.programme }}</p>
          <p class="mt-2 font-semibold">{{ methods[row.method] }} {{ row.minimum_score ? '· Mínimo de ' + row.minimum_score + '%' : '' }}</p>
          <p class="whitespace-pre-line">{{ row.criteria }}</p>
        </details>
        <p v-if="row.trained_on">{{ formatDate(row.trained_on) }} · {{ row.training_reference }}</p>
        <p v-if="row.assessed_on">{{ formatDate(row.assessed_on) }} · {{ row.outcome === 'passed' ? 'Cumpre os critérios' : 'Precisa de reforço' }}{{ row.score != null ? ' · ' + row.score + '%' : '' }}</p>
        <p v-if="row.authorized_until">Autorização até {{ formatDate(row.authorized_until) }}</p>
        <p v-if="row.operation === 'distribute'">Confirmar leitura até {{ formatDate(row.due_on) }}</p>
        <p v-for="(note, i) in [row.reason, row.evidence].filter(Boolean)" :key="i" class="whitespace-pre-line">{{ note }}</p>
        <p v-if="row.next_steps" class="whitespace-pre-line"><strong>Reforço</strong> · {{ row.next_steps }}</p>
        <div v-if="row.editions.length" class="flex flex-wrap gap-x-3 gap-y-1 pt-1 text-xs">
          <span v-for="edition in row.editions" :key="edition.url">
            <Link :href="edition.url" class="ds-link">{{ edition.name }}</Link>
            <span v-if="edition.read_at" class="pl-muted"> · Leitura confirmada em {{ formatDate(edition.read_at, true) }}</span>
          </span>
        </div>
        <a v-for="file in row.files" :key="file.url" :href="file.url" class="ds-link inline-flex min-w-0 items-center gap-1 justify-self-start py-1">
          <Paperclip class="size-4 shrink-0" aria-hidden="true" /><span class="min-w-0">{{ file.name }}</span>
        </a>
      </li>
    </ol>
  </section>
</template>
