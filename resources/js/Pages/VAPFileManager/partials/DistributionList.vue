<script setup>
import { computed } from 'vue'
import { Bell, Check, Send } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  revision: { type: String, default: '' },
  deliveries: { type: Array, default: () => [] },
  reading: { type: Object, default: null },
  manage: Boolean,
  available: Boolean,
  showReceipt: Boolean,
  canConfirm: Boolean,
  selected: Boolean,
})
const emit = defineEmits(['action', 'preview'])
const current = computed(() => props.deliveries.filter(item => item.active).sort((a, b) => Number(!!a.confirmed_at) - Number(!!b.confirmed_at) || a.due_on.localeCompare(b.due_on)))
const history = computed(() => props.deliveries.filter(item => !item.active))
const others = computed(() => (props.reading?.people ?? []).filter(person => !current.value.some(item => item.user_id === person.id)))
const reminders = computed(() => current.value.filter(item => item.remind))
const late = computed(() => current.value.filter(item => item.late).length)
</script>

<template>
  <section class="pl-panel" aria-labelledby="delivery-title">
    <header class="pl-panel-head flex-wrap gap-3">
      <h2 id="delivery-title" class="pl-k">{{ deliveries.length || manage ? 'Distribuição' : 'Leitura' }}{{ revision ? ' · ' + revision : '' }}</h2>
      <button v-if="manage && available" type="button" class="ds-table-action" @click="emit('action', 'distribute')"><Send aria-hidden="true" /> Distribuir {{ revision }}</button>
    </header>
    <div v-if="revision" class="grid gap-3 p-5 text-sm">
      <p v-if="reading?.instructions" class="whitespace-pre-line wrap-anywhere">{{ reading.instructions }}</p>
      <p v-if="reading?.mine" class="flex items-center gap-2"><Check aria-hidden="true" class="size-4 text-[var(--pl-ok)]" /> Confirmou a leitura a {{ formatDate(reading.mine, true) }}</p>
      <div v-else-if="reading?.asked" class="flex flex-wrap items-center justify-between gap-3">
        <p>Confirme a leitura da {{ revision }}{{ reading.due_on ? ' até ' + formatDate(reading.due_on) : '' }}.</p>
        <button v-if="showReceipt" type="button" class="ds-button ds-button-secondary" :disabled="!canConfirm" @click="selected ? emit('action', 'acknowledge') : emit('preview')">{{ selected ? 'Li e compreendi' : 'Ler ' + revision }}</button>
      </div>
      <template v-if="reading?.people && reading.expected">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p><strong class="pl-num">{{ reading.confirmed }} de {{ reading.expected }}</strong> confirmaram a leitura <span v-if="late" class="text-[var(--pl-bad)]"> · {{ late }} em atraso</span></p>
          <button v-if="manage && reminders.length" type="button" class="ds-table-action" @click="emit('action', 'remind')"><Bell aria-hidden="true" /> Lembrar pendentes ({{ reminders.length }})</button>
        </div>
        <progress :value="reading.confirmed" :max="reading.expected" aria-label="Leituras confirmadas" class="h-1.5 w-full accent-[var(--pl-accent)]" />
      </template>
      <p v-else-if="manage && !current.length" class="text-[var(--pl-muted)]">{{ available ? 'Envie a revisão em vigor a pessoas específicas, com prazo e instruções de leitura.' : 'Não há novos destinatários elegíveis nesta revisão.' }}</p>
    </div>
    <ul v-if="current.length">
      <li v-for="copy in current" :key="copy.id" class="copy">
        <div class="min-w-0 flex-1">
          <p class="font-medium wrap-anywhere">{{ copy.name }}</p>
          <p v-if="copy.confirmed_at" class="pl-muted">{{ formatDate(copy.confirmed_at, true) }}</p>
          <p v-else class="pl-muted">Até {{ formatDate(copy.due_on) }}{{ copy.reminded_at ? ' · Lembrete a ' + formatDate(copy.reminded_at) : '' }}</p>
          <details class="mt-1 text-xs"><summary class="ds-link">Entrega</summary>
            <p class="mt-1">Por {{ copy.sender || 'pessoa removida' }} a {{ formatDate(copy.at, true) }}</p>
            <p v-if="copy.instructions" class="whitespace-pre-line wrap-anywhere">{{ copy.instructions }}</p>
          </details>
        </div>
        <StatusChip :tone="copy.confirmed_at ? 'ok' : !copy.eligible || copy.late ? 'bad' : 'wait'">{{ copy.confirmed_at ? 'Confirmada' : !copy.eligible ? 'Sem acesso' : copy.late ? 'Em atraso' : 'Por ler' }}</StatusChip>
        <button v-if="manage" type="button" class="ds-link" :aria-label="'Retirar cópia de ' + copy.name" @click="emit('action', 'withdraw', copy)">Retirar</button>
      </li>
    </ul>
    <details v-if="others.length" class="border-t border-[var(--pl-line)] p-5 text-sm">
      <summary class="ds-link">Leitura por acesso ao documento ({{ others.length }})</summary>
      <ul class="mt-2 grid gap-2"><li v-for="person in others" :key="person.id" class="flex justify-between gap-3"><span>{{ person.name }}</span><span class="pl-muted">{{ person.at ? formatDate(person.at) : 'Por ler' }}</span></li></ul>
    </details>
    <details v-if="history.length" class="border-t border-[var(--pl-line)] p-5 text-sm">
      <summary class="ds-link">Distribuições anteriores ({{ history.length }})</summary>
      <ul class="mt-3 grid gap-3">
        <li v-for="copy in history" :key="copy.id">
          <strong>{{ copy.revision }} · {{ copy.name }}</strong>
          <p class="pl-muted">Entregue a {{ formatDate(copy.at) }} · {{ copy.confirmed_at ? 'Leitura confirmada a ' + formatDate(copy.confirmed_at) : 'Sem confirmação' }}</p>
          <p v-if="copy.withdrawn_at" class="wrap-anywhere">Retirada por {{ copy.revoker }} a {{ formatDate(copy.withdrawn_at) }} · {{ copy.withdrawal_reason }}</p>
        </li>
      </ul>
    </details>
  </section>
</template>

<style scoped>
.copy { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 14px 20px; border-top: 1px solid var(--pl-line); font-size: var(--type-body); }
.copy > div { flex-basis: 12rem; }
.copy .pl-muted { font-size: var(--type-caption); }
</style>
