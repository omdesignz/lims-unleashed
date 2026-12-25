<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, Link2, Unlink2 } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'

defineProps({
  risk: { type: Object, required: true }, canLink: Boolean, canOpenCase: Boolean,
})
defineEmits(['work'])
</script>

<template>
  <section id="risk-sources" tabindex="-1" class="pl-panel min-w-0 scroll-mt-24" aria-labelledby="sources-title">
    <header class="pl-panel-head">
      <h2 id="sources-title" class="pl-k">Registos associados · {{ risk.connections.length }}</h2>
      <button v-if="canLink" type="button" class="ds-link inline-flex items-center gap-1 py-1 text-sm" @click="$emit('work', 'link')"><Link2 class="size-4" aria-hidden="true" /> Associar</button>
    </header>
    <ul v-if="risk.connections.length" class="divide-y divide-[var(--pl-line)] text-sm">
      <li v-for="(row, index) in risk.connections" :key="index" class="grid min-w-0 gap-1 p-4 wrap-anywhere">
        <p v-if="row.restricted" class="text-[var(--pl-muted)]">Registo com acesso reservado</p>
        <template v-else>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold">{{ row.label }}</h3>
            <button v-if="canLink" type="button" class="px-1 py-1 text-[var(--pl-muted)] hover:text-[var(--pl-fg)]" :aria-label="'Retirar ligação a ' + (row.reference || row.label)" title="Retirar ligação" @click="$emit('work', 'unlink', row)"><Unlink2 class="size-4" aria-hidden="true" /></button>
          </div>
          <Link v-if="row.url" :href="row.url" class="ds-link inline-flex items-center gap-1 justify-self-start">{{ row.reference }} <ArrowUpRight aria-hidden="true" class="size-3.5 shrink-0" /></Link>
          <p v-if="row.title" class="line-clamp-3">{{ row.title }}</p>
          <p class="text-xs text-[var(--pl-muted)]">{{ row.state || 'Origem indisponível' }}</p>
        </template>
        <div v-if="row.await_resolution || (canLink && !row.missing && ['audit_check','non_conformity','corrective_action'].includes(row.type))" class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
          <StatusChip v-if="row.await_resolution" :tone="row.ready ? 'ok' : 'wait'">{{ row.ready ? 'Condição cumprida' : row.restricted ? 'Acesso necessário' : 'Aguarda conclusão' }}</StatusChip>
          <button v-if="canLink && !row.restricted && !row.missing" type="button" class="ds-link py-1 text-xs" @click="$emit('work', 'condition', row)">{{ row.await_resolution ? 'Rever condição' : 'Exigir conclusão' }}</button>
        </div>
      </li>
    </ul>
    <p v-else class="p-4 text-sm text-[var(--pl-muted)]">{{ canLink ? 'Associe uma constatação, não conformidade, acção correctiva ou revisão pela gestão.' : 'Sem registos associados.' }}</p>
    <div v-if="canOpenCase" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm">
      <Link :href="route('vap_non_conformities.create', { risk: risk.id })" class="ds-link inline-flex items-center gap-1">Abrir não conformidade <ArrowUpRight class="size-4" aria-hidden="true" /></Link>
    </div>
  </section>
</template>
