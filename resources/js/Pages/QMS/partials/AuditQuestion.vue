<script setup>
import { Pencil } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { answers, findingTone } from '@/Support/audits.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({
  check: { type: Object, required: true },
  editable: Boolean,
})
defineEmits(['edit', 'answer', 'follow'])
</script>

<template>
  <li class="grid gap-3 p-4 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="flex flex-wrap items-center gap-2">
        <span class="pl-num text-xs text-[var(--pl-muted)]">{{ check.reference }}{{ check.clause && check.clause !== check.family ? ' · ' + check.clause : '' }}</span>
        <StatusChip v-if="check.verdict" :tone="answers[check.verdict].tone">{{ answers[check.verdict].label }}</StatusChip>
      </div>
      <button v-if="editable && !check.protected && !check.files.length" type="button" class="ds-table-action" :aria-label="'Editar a questão ' + check.reference" @click="$emit('edit', check)">
        <Pencil aria-hidden="true" /> Editar questão
      </button>
    </div>
    <p class="font-medium wrap-anywhere">{{ check.question }}</p>
    <div v-if="check.evidence || check.answered_at" class="grid gap-1 border-l-2 border-[var(--pl-line-strong)] pl-3">
      <p v-if="check.evidence" class="whitespace-pre-line wrap-anywhere">{{ check.evidence }}</p>
      <a v-for="file in check.files" :key="file.id" :href="file.url" class="ds-link justify-self-start wrap-anywhere">{{ file.name }}</a>
      <p v-if="check.answered_at" class="text-xs text-[var(--pl-muted)]">{{ check.answered_by || 'Autor indisponível' }} · {{ formatDate(check.answered_at, true) }}</p>
    </div>
    <div v-if="editable && !check.verdict" class="flex flex-wrap gap-1.5" role="group" :aria-label="'Resposta à questão ' + check.reference">
      <button v-for="(answer, key) in answers" :key="key" type="button" class="ds-button ds-button-secondary !min-h-10 !px-2.5 !text-xs" @click="$emit('answer', check, key)">{{ answer.label }}</button>
    </div>
    <div v-else-if="check.follow_up || (editable && check.verdict && !check.protected)" class="flex flex-wrap items-center gap-3">
      <template v-if="check.follow_up">
        <StatusChip :tone="findingTone(check.follow_up)">{{ check.follow_up.label }}</StatusChip>
        <button type="button" class="ds-link" @click="$emit('follow', check.id)">{{ check.non_conformity?.nc_number || 'Ver constatação' }}</button>
      </template>
      <button v-if="editable && !check.protected" type="button" class="ds-link" @click="$emit('answer', check)">Alterar resposta</button>
    </div>
    <span v-else-if="!check.verdict" class="text-[var(--pl-muted)]">Por responder</span>
  </li>
</template>
