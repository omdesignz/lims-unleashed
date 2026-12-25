<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import PendingReagentSources from '@/Components/vap-inventory/PendingReagentSources.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { withUnit } from '@/Support/inventory.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ record: { type: Object, required: true } })
</script>

<template>
  <div class="grid min-w-0 gap-6">
    <section v-if="record.prepared" class="pl-panel min-w-0" aria-label="Registo de preparação">
      <div class="pl-panel-head flex-wrap gap-2">
        <h2 class="pl-k">Preparação interna</h2>
        <span class="pl-num text-xs text-[var(--pl-muted)]">{{ formatDate(record.date) }}</span>
      </div>
      <dl class="pl-facts">
        <div class="pl-fact"><dt>Responsável</dt><dd>{{ record.operator }}</dd></div>
        <div class="pl-fact"><dt>Quantidade inicial</dt><dd class="pl-num">{{ withUnit(record.quantity, record.unit) }}</dd></div>
        <div class="pl-fact"><dt>Procedimento ou registo</dt><dd class="wrap-anywhere">{{ record.reference }}</dd></div>
        <div v-if="record.storage" class="pl-fact"><dt>Conservação</dt><dd class="wrap-anywhere">{{ record.storage }}</dd></div>
        <div v-if="record.equipment" class="pl-fact"><dt>Equipamento</dt><dd>
          <Link v-if="record.equipment.url" class="ds-link" :href="record.equipment.url">{{ record.equipment.name }}</Link>
          <span v-else>{{ record.equipment.name }} · arquivado</span>
        </dd></div>
      </dl>
      <p v-if="record.notes" class="whitespace-pre-line wrap-anywhere px-5 py-4 text-sm">{{ record.notes }}</p>
      <div class="pl-panel-head border-t border-[var(--pl-line)]"><h3 class="pl-k">Lotes de origem · {{ record.inputs.length }}</h3></div>
      <PendingReagentSources v-if="record.pendingSources.length" :lots="record.pendingSources" class="mx-5 mt-4" />
      <div v-for="source in record.inputs" :key="source.id" class="pl-row flex-wrap gap-3">
        <div class="min-w-0 flex-1 wrap-anywhere">
          <Link class="ds-link" :href="route('vap-inventory.lots.show', source.id)">{{ source.number }} · {{ source.item }}</Link>
          <p v-if="source.certificate" class="mt-1 text-xs pl-muted">Certificado · <Link class="ds-link" :href="source.certificate.url">{{ source.certificate.number }} · v{{ source.certificate.version }}</Link></p>
          <p v-if="source.expiry" class="mt-1 text-xs text-[var(--pl-muted)]">Validade no registo · {{ formatDate(source.expiry) }}</p>
        </div>
        <Link class="ds-link pl-num inline-flex items-center gap-1" :href="route('vap-inventory.reagents.consumption.show', source.consumption)"
          :aria-label="'Ver consumo de ' + withUnit(source.quantity, source.unit) + ' do lote ' + source.number">
          {{ withUnit(source.quantity, source.unit) }} <ArrowUpRight class="size-4" aria-hidden="true" />
        </Link>
      </div>
      <template v-if="record.certificates.length || record.incidents.length">
        <div class="pl-panel-head border-t border-[var(--pl-line)]"><h3 class="pl-k">Rastreabilidade metrológica</h3></div>
        <Link v-for="issue in record.incidents" :key="'issue-' + issue.id" class="pl-row flex-wrap gap-2" :href="issue.url">
          <span class="ds-link min-w-0 wrap-anywhere">{{ issue.reference }} · {{ issue.number }}</span>
          <span class="text-xs">{{ issue.status }}</span>
        </Link>
        <Link v-for="cert in record.certificates" :key="cert.id" class="pl-row flex-wrap gap-2" :href="cert.url">
          <div class="min-w-0 flex-1 wrap-anywhere">
            <span class="ds-link">{{ cert.code }} · {{ cert.number }}</span>
            <p v-if="cert.chain.length" class="mt-1 text-xs text-[var(--pl-muted)]">{{ cert.chain.join(' → ') }}</p>
          </div>
          <StatusChip v-if="cert.blocked" tone="bad">Referência suspensa</StatusChip>
          <ArrowUpRight class="size-4" aria-hidden="true" />
        </Link>
      </template>
    </section>
    <section v-if="record.outputs.length || record.controls.length" class="pl-panel min-w-0" aria-label="Utilizações rastreadas">
      <div class="pl-panel-head"><h2 class="pl-k">Utilizações deste lote e das suas parcelas</h2></div>
      <Link v-for="row in record.outputs" :key="'batch-' + row.id" :href="row.url" class="pl-row gap-3">
        <span class="min-w-0 wrap-anywhere">
          <span class="block text-xs text-[var(--pl-muted)]">Preparação · {{ formatDate(row.used_on) }}</span>
          <span class="ds-link">{{ row.code }} · {{ row.name }}</span>
        </span>
        <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" />
      </Link>
      <Link v-for="row in record.controls" :key="'entry-' + row.id" :href="row.url" class="pl-row flex-nowrap! gap-2">
        <span class="min-w-0 flex-1 wrap-anywhere">
          <span class="block text-xs text-[var(--pl-muted)]">Controlo interno · {{ row.code || '#' + row.id }}</span>
          <span class="ds-link">{{ row.name || 'Consultar controlo' }}</span>
        </span>
        <StatusChip v-if="row.review" tone="wait">Rever</StatusChip>
        <ArrowUpRight class="size-4" aria-hidden="true" />
      </Link>
    </section>
  </div>
</template>
