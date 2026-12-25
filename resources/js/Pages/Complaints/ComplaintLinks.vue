<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, Link2, Unlink, TriangleAlert } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'

defineProps({
  complaint: { type: Object, required: true }, links: { type: Array, required: true },
  dependencies: { type: Object, required: true }, suggestions: { type: Array, required: true },
  editable: Boolean, canOpen: Boolean,
})
defineEmits(['work'])
</script>

<template>
  <section id="complaint-links" class="pl-panel min-w-0 scroll-mt-24" aria-labelledby="complaint-links-heading">
    <div class="pl-panel-head">
      <h2 id="complaint-links-heading" class="font-semibold">Não conformidades e acções</h2>
      <button v-if="editable" type="button" class="ds-link inline-flex min-h-9 items-center gap-1 text-sm" @click="$emit('work', 'link')"><Link2 class="size-4" aria-hidden="true" />Associar</button>
    </div>
    <div class="grid min-w-0 gap-4 p-4 text-sm">
      <p v-if="dependencies.outdated" class="text-[var(--pl-bad)]">O trabalho associado mudou após o encerramento. Reabra a reclamação para verificar novamente.</p>
      <p v-else-if="dependencies.blocked" class="pl-muted">O cliente já pode receber uma resposta. O encerramento aguarda a conclusão do trabalho associado.</p>
      <p v-else-if="!links.length" class="pl-muted">Se houver um desvio, associe o registo existente ou abra um dossier com os dados da reclamação.</p>
      <ul v-if="links.length" class="grid min-w-0 gap-4">
        <li v-for="row in links" :key="row.type + row.id" class="grid min-w-0 gap-2 wrap-anywhere">
          <div class="flex flex-wrap items-center justify-between gap-1">
            <StatusChip :tone="row.ready ? 'ok' : row.missing ? 'bad' : 'wait'">{{ row.state || 'Origem indisponível' }}</StatusChip>
            <button v-if="editable" type="button" class="ds-icon-button" :aria-label="'Retirar ligação a ' + (row.reference || row.id)" @click="$emit('work', 'unlink', row)"><Unlink aria-hidden="true" /></button>
          </div>
          <Link v-if="row.url" :href="row.url" class="ds-link">{{ row.reference }} · {{ row.title }} <ArrowUpRight class="inline size-3.5" aria-hidden="true" /></Link>
          <p v-else>Registo #{{ row.id }} indisponível</p>
          <ul v-if="row.actions.length" class="grid min-w-0 gap-3 border-l border-[var(--pl-line)] pl-3">
            <li v-for="action in row.actions" :key="action.id">
              <Link :href="action.url" class="ds-link text-xs">{{ action.title || action.reference }}</Link>
              <p class="pl-muted text-xs">{{ action.reference }} · {{ action.state }}</p>
            </li>
          </ul>
        </li>
      </ul>
      <Link v-if="editable && canOpen" :href="route('vap_non_conformities.create', { complaint: complaint.id })" class="ds-button ds-button-secondary"><TriangleAlert aria-hidden="true" />Abrir não conformidade</Link>
      <div v-if="suggestions.length" class="grid gap-2 border-t border-[var(--pl-line)] pt-3">
        <p class="pl-muted text-xs">Mencionam a referência, sem ligação confirmada</p>
        <Link v-for="row in suggestions" :key="row.id" class="ds-link wrap-anywhere" :href="route('vap_non_conformities.show', row.id)">{{ row.nc_number }} · {{ row.title }}</Link>
      </div>
    </div>
  </section>
</template>
