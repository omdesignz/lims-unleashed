<script setup>
import LinkedRisks from '@/Components/LinkedRisks.vue'
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, ChevronDown } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { decisionOptions, decisionTones } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  linkedRisks: { type: Array, default: () => [] },
  item: { type: Object, required: true }, categories: { type: Object, required: true },
  meetingDate: { type: String, required: true },
  topic: { type: Object, default: null }, expanded: Boolean, canEdit: Boolean, canWork: Boolean, writable: Boolean,
})
const emit = defineEmits(['toggle', 'work'])
const labels = {
  implement: 'Registar execução', verify: 'Confirmar eficácia', rework: 'Pedir nova execução', note: 'Registar evolução',
  reassign: 'Actualizar plano', reopen: 'Reabrir', withdraw: 'Revogar', discard: 'Retirar proposta', edit: 'Editar proposta',
}
const options = computed(() => decisionOptions(props.item, props))
const documents = computed(() => props.item.events.flatMap(event => event.files.map(file => ({ ...file, label: event.label }))))
const latest = computed(() => props.item.events.find(event => event.note))
</script>

<template>
  <article :id="'decision-' + item.id" class="pl-panel min-w-0 scroll-mt-24 text-sm">
    <h3>
      <button type="button" class="flex w-full items-center gap-3 p-4 text-left font-normal tracking-normal hover:bg-[var(--pl-layer)]"
        :aria-expanded="expanded" :aria-controls="expanded ? 'body-' + item.id : undefined" @click="emit('toggle')">
        <span class="grid min-w-0 flex-1 gap-2">
          <span class="flex flex-wrap items-center gap-2">
            <span class="pl-num text-xs">{{ item.reference }}</span>
            <StatusChip :tone="decisionTones[item.state]">{{ item.label }}</StatusChip>
            <StatusChip v-if="item.needs_owner" tone="bad">Reatribuir</StatusChip>
            <StatusChip v-if="item.late" tone="bad">Em atraso</StatusChip>
            <span class="text-xs text-[var(--pl-muted)]">{{ categories[item.category] }}</span>
          </span>
          <strong class="whitespace-pre-line wrap-anywhere" :class="{ 'line-clamp-2': !expanded }">{{ item.decision }}</strong>
          <span class="flex flex-wrap gap-x-2 gap-y-1 text-xs text-[var(--pl-muted)]">
            <span>{{ item.owner || 'Por atribuir' }}</span>
            <span v-if="item.verified_at">· Verificada em {{ formatDate(item.verified_at) }}</span>
            <template v-else>
              <span :class="{ 'font-semibold text-[var(--pl-bad)]': item.late && item.state !== 'implemented' }">· Executar até {{ formatDate(item.due_on) }}</span>
              <span :class="{ 'font-semibold text-[var(--pl-bad)]': item.late && item.state === 'implemented' }">· Verificar até {{ formatDate(item.verify_on) }}</span>
            </template>
          </span>
        </span>
        <ChevronDown class="size-4 shrink-0" :class="{ 'rotate-180': expanded }" aria-hidden="true" />
      </button>
    </h3>
    <div v-if="expanded" :id="'body-' + item.id" class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] p-4">
      <div class="grid gap-1">
        <h4 class="pl-k">Critério de eficácia</h4>
        <p class="whitespace-pre-line wrap-anywhere">{{ item.criterion }}</p>
      </div>
      <div v-if="topic || item.source" class="grid min-w-0 gap-1">
        <h4 class="pl-k">{{ topic?.label || 'Origem' }}</h4>
        <Link v-if="item.source" :href="item.source.url" class="ds-link flex items-center gap-1 wrap-anywhere">{{ item.source.reference }} · {{ item.source.state }} <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" /></Link>
        <p v-if="item.source" class="text-xs text-[var(--pl-muted)] wrap-anywhere">{{ item.source.title }}</p>
      </div>
      <p v-if="item.needs_owner" class="pl-banner pl-banner-warn">O responsável já não tem acesso às revisões. Escolha outra pessoa em {{ item.state === 'proposed' ? 'Editar proposta' : 'Actualizar plano' }}.</p>
      <p v-if="item.state === 'proposed' && item.due_on < meetingDate" class="pl-banner pl-banner-warn">O prazo de execução é anterior à reunião. Edite a proposta para rever as datas.</p>
      <p v-if="item.restricted" class="pl-banner">O registo de origem está reservado a pessoas com acesso a esta entrada.</p>
      <p v-if="item.missing_source" class="pl-banner pl-banner-warn">A origem deixou de estar disponível.<template v-if="item.state === 'proposed'"> Reveja a ligação antes de submeter a acta.</template></p>
      <p v-if="item.outdated" class="pl-banner pl-banner-bad">A origem mudou após a verificação. A decisão voltou ao seguimento.</p>
      <p v-if="item.blocked && item.state !== 'withdrawn'" class="pl-banner pl-banner-warn">A confirmação da eficácia aguarda a conclusão do trabalho na origem.</p>
      <div v-if="latest" class="grid min-w-0 gap-1 border-l-2 border-[var(--pl-accent)] pl-3">
        <p class="font-semibold">{{ latest.label }} · {{ latest.by }}</p>
        <span class="text-xs text-[var(--pl-muted)]">{{ formatDate(latest.at, true) }}</span>
        <p class="whitespace-pre-line wrap-anywhere">{{ latest.note }}</p>
      </div>
      <div v-if="documents.length" class="grid min-w-0 gap-1">
        <h4 class="pl-k">Documentos de suporte</h4>
        <p v-for="file in documents" :key="file.url" class="wrap-anywhere">
          <a :href="file.url" class="ds-link">{{ file.name }}</a> <span class="text-xs text-[var(--pl-muted)]">· {{ file.label }}</span>
        </p>
      </div>
      <div v-if="options.length" class="flex flex-wrap gap-2">
        <button v-for="operation in options" :key="operation" type="button" class="ds-button"
          :class="['implement', 'verify'].includes(operation) ? 'ds-button-primary' : ['withdraw', 'discard'].includes(operation) ? 'ds-button-ghost' : 'ds-button-secondary'"
          @click="emit('work', operation)">{{ labels[operation] }}</button>
      </div>
      <LinkedRisks :items="linkedRisks" source-type="review_decision" :source-id="['proposed', 'withdrawn'].includes(item.state) || item.source_type === 'risk' ? null : item.id" />
      <details v-if="item.events.length">
        <summary class="cursor-pointer font-semibold">Histórico da decisão · {{ item.events.length }}</summary>
        <ol class="mt-3 grid gap-3">
          <li v-for="(event, index) in item.events" :key="index" class="grid min-w-0 gap-1 border-l-2 border-[var(--pl-line)] pl-3">
            <p><strong>{{ event.label }}</strong> · {{ event.by }} · {{ formatDate(event.at, true) }}</p>
            <p v-if="['propose','edit','reassign'].includes(event.operation)" class="text-xs text-[var(--pl-muted)]">{{ event.owner }} · Execução até {{ formatDate(event.due_on) }} · Verificação até {{ formatDate(event.verify_on) }}</p>
            <p v-if="event.note" class="whitespace-pre-line wrap-anywhere">{{ event.note }}</p>
            <a v-for="file in event.files" :key="file.url" :href="file.url" class="ds-link justify-self-start wrap-anywhere">{{ file.name }}</a>
          </li>
        </ol>
      </details>
    </div>
  </article>
</template>
