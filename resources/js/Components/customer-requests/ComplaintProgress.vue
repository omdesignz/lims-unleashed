<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, CircleCheck } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ ticket: { type: Object, required: true }, portal: Boolean })
const item = computed(() => props.ticket.complaint)
const timeline = computed(() => [
  ['Registo no portal', props.ticket.submitted_at],
  ['Recepção confirmada', item.value.acknowledged_at],
  ['Resposta do laboratório', item.value.resolved_at, item.value.response_due_on],
  ['Encerramento', item.value.closed_at, null],
])
</script>

<template>
  <section class="grid min-w-0 gap-4 text-sm">
    <div>
      <h2 class="pl-d3">Acompanhamento</h2>
      <p class="pl-num pl-acc mt-1 font-semibold">{{ item.reference }}</p>
    </div>
    <ol class="grid gap-4 border-y border-[var(--pl-line)] py-4">
      <li v-for="[title, when, due] in timeline" :key="title" class="flex items-start gap-2">
        <CircleCheck v-if="when" class="size-5 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />
        <span v-else class="mt-1 mx-1 size-3 shrink-0 rounded-full border border-[var(--pl-muted)]" />
        <div>
          <strong :class="{ 'pl-muted font-normal': !when }">{{ title }}</strong>
          <p v-if="when" class="pl-muted text-xs">{{ formatDate(when, true) }}</p>
          <p v-else-if="due" class="pl-acc mt-1 text-xs">Prevista até {{ formatDate(due) }}</p>
        </div>
      </li>
    </ol>
    <p v-if="item.feedback === 'accepted'" class="font-medium">Resposta aceite · {{ formatDate(item.feedback_at, true) }}</p>
    <p v-if="item.follow_up_on && !item.closed_at" class="pl-muted">Seguimento previsto até {{ formatDate(item.follow_up_on) }}</p>
    <Link v-if="item.subject?.id" :href="route(portal ? 'portal.requests.conversation' : 'customerrequests.conversation', item.subject.id)" class="ds-link inline-flex items-center gap-2">
      <span>Pedido de origem · {{ item.subject.reference || 'REQ-' + item.subject.id }}</span> <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
    </Link>
    <p v-else-if="item.subject" class="pl-muted">Pedido de origem · {{ item.subject.reference }} · Arquivado</p>
  </section>
</template>
