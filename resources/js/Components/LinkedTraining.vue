<script setup>
import { useId } from 'vue'
import { Link } from '@inertiajs/vue3'
import { GraduationCap } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ panel: { type: Object, default: null }, document: Boolean })
const id = useId()
</script>

<template>
  <section v-if="panel && (panel.new_url || panel.entries.length || panel.blocked)" class="pl-panel min-w-0" :aria-labelledby="id">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 :id="id" class="pl-k">Formação e competência</h2>
      <Link v-if="panel.new_url" :href="panel.new_url" class="ds-table-action"><GraduationCap aria-hidden="true" /> Planear formação</Link>
    </header>
    <p v-if="panel.blocked" class="pl-banner pl-banner-bad mx-4 my-3 text-sm" role="status">Há formação por concluir. Para confirmar o seguimento, registe a autorização ou justifique a retirada do pedido.</p>
    <p v-else-if="!panel.entries.length" class="px-5 py-4 text-sm pl-muted">{{ document ? 'Prepare a equipa para aplicar a revisão em vigor.' : 'Associe uma necessidade de formação ou comprove a competência com um plano existente.' }}</p>
    <ul class="text-sm">
      <li v-for="(row, index) in panel.entries" :key="row.id + '-' + index" class="grid gap-1 border-t border-[var(--pl-line)] px-5 py-4 wrap-anywhere">
        <div class="flex flex-wrap items-center gap-2">
          <span class="pl-num text-xs">{{ row.reference }} <template v-if="row.revision">· {{ row.revision }}</template></span>
          <StatusChip :tone="row.withdrawal ? 'neutral' : row.changed || row.stage === 'Caducada' || ['withdrawn', 'suspended'].includes(row.status) ? 'bad' : row.status === 'authorized' ? 'ok' : 'wait'">{{ row.withdrawal ? 'Pedido retirado' : row.stage }}</StatusChip>
        </div>
        <Link :href="row.url" class="ds-link justify-self-start">{{ row.name }} · {{ row.capability }}</Link>
        <p v-if="row.withdrawal" class="pl-muted">{{ row.withdrawal }}</p>
        <p v-else-if="row.changed && !['replaced', 'withdrawn', 'cancelled'].includes(row.status)" class="text-[var(--pl-bad)]">Rever o impacto na competência.</p>
        <p v-else-if="row.fulfilled_at" class="pl-muted">Pedido cumprido em {{ formatDate(row.fulfilled_at) }}</p>
        <p v-else-if="['identified', 'planned', 'trained', 'passed'].includes(row.status)" class="pl-muted">Concluir até {{ formatDate(row.due_on) }}</p>
      </li>
    </ul>
  </section>
</template>
