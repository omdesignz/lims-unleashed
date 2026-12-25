<script setup>
import { computed } from 'vue'
import { LockKeyhole, MessagesSquare } from '@lucide/vue'
import ComplaintFiles from '@/Components/customer-requests/ComplaintFiles.vue'
import { complaintEvents, complaintOutcomes, describeComplaintEntry } from '@/Support/complaints.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ events: { type: Array, required: true }, history: { type: Array, required: true } })
const older = computed(() => props.history.filter(row => !row.operation).map(describeComplaintEntry))
const fields = { investigation: 'Verificações', root_cause: 'Causa ou fundamento', corrective_action: 'Medidas', response: 'Proposta de resposta' }
const channel = { phone: 'Telefone', email: 'E-mail', letter: 'Carta', meeting: 'Reunião' }
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="complaint-events">
    <header class="pl-panel-head"><h2 id="complaint-events" class="font-semibold">Histórico e evidências</h2></header>
    <ol class="pl-history text-sm wrap-anywhere">
      <li v-for="row in events" :key="row.revision" :data-tone="['dispute', 'reopen', 'return'].includes(row.operation) ? 'bad' : ['accept', 'approve', 'close'].includes(row.operation) ? 'ok' : undefined">
        <div class="flex flex-wrap items-baseline justify-between gap-1">
          <h3>{{ complaintEvents[row.operation] || 'Registo actualizado' }}</h3>
          <span class="pl-muted inline-flex items-center gap-1 text-xs">
            <component :is="row.shared ? MessagesSquare : LockKeyhole" class="size-3.5 shrink-0" aria-hidden="true" />{{ row.shared ? 'Portal' : 'Interno' }}
          </span>
        </div>
        <p class="pl-muted text-xs">{{ row.by }} · <time :datetime="row.at">{{ formatDate(row.at, true) }}</time><template v-if="row.channel"> · {{ channel[row.channel] }}</template></p>
        <p v-if="row.owner" class="mt-1">Responsável · {{ row.owner }}</p>
        <p v-if="row.reviewer" class="mt-1">Revisão · {{ row.reviewer }}</p>
        <p v-if="row.independent" class="mt-1">Independência confirmada pelo revisor.</p>
        <p v-if="row.reason || row.source_reference" class="mt-1 whitespace-pre-line"><strong v-if="row.shared && row.reason">Justificação interna · </strong>{{ [row.source_reference, row.reason].filter(Boolean).join(' · ') }}</p>
        <p v-if="row.body && !row.shared" class="mt-1 whitespace-pre-line">{{ row.body }}</p>
        <p v-if="row.changes.response_due_on" class="mt-1">Responder até {{ formatDate(row.changes.response_due_on) }}</p>
        <p v-if="row.changes.follow_up_on" class="mt-1">Seguimento até {{ formatDate(row.changes.follow_up_on) }}</p>
        <details v-if="Object.keys(fields).some(key => row.changes[key]) || row.changes.outcome" class="mt-2">
          <summary class="ds-link cursor-pointer">Alterações da investigação</summary>
          <p v-if="row.changes.outcome" class="mt-2">{{ complaintOutcomes[row.changes.outcome] }}</p>
          <template v-for="(label, field) in fields" :key="field">
            <p v-if="row.changes[field]" class="mt-2 whitespace-pre-line"><strong>{{ label }}</strong> · {{ row.changes[field] }}</p>
          </template>
        </details>
        <p v-if="row.shared && !row.share_files && row.files?.length" class="pl-muted mt-2 text-xs">Documentos internos</p>
        <ComplaintFiles :files="row.files" />
      </li>
      <li v-for="row in older" :key="'old-' + row.id" :data-tone="row.tone">
        <h3>{{ row.title }}</h3>
        <p class="pl-muted text-xs">{{ row.actor }} · {{ formatDate(row.at, true) }}</p>
        <p v-if="row.detail">{{ row.detail }}</p>
      </li>
    </ol>
    <p v-if="!events.length && !older.length" class="pl-muted p-4 text-sm">Ainda não há alterações registadas.</p>
  </section>
</template>
