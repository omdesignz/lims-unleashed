<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, Paperclip } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import { withUnit } from '@/Support/inventory.mjs'
import { materialProperty } from '@/Support/referenceMaterials.mjs'

defineProps({ version: { type: Object, required: true }, unit: { type: String, default: '' } })
</script>

<template>
  <div class="grid min-w-0 gap-4 text-sm wrap-anywhere">
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
      <div>
        <p class="pl-k pl-muted">Produtor</p>
        <p class="mt-1 font-medium">{{ version.producer }}</p>
        <p class="mt-1 pl-muted">{{ version.matrix }}</p>
      </div>
      <div>
        <p class="pl-k pl-muted">Lote declarado</p>
        <p class="pl-num mt-1 font-medium">{{ version.producer_lot }}</p>
        <p class="mt-1 pl-muted">{{ version.kind === 'certified' ? 'Material certificado' : 'Material de referência' }}</p>
      </div>
      <div class="max-sm:col-span-2">
        <p class="pl-k pl-muted">Validade do documento</p>
        <p class="pl-num mt-1 font-medium">{{ formatDate(version.expires_on) }}</p>
        <p class="mt-1 pl-muted">Emitido em {{ formatDate(version.issued_on) }}</p>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-y border-[var(--pl-line)] py-3">
      <a v-for="file in version.files" :key="file.url" :href="file.url" class="ds-link inline-flex min-w-0 items-center gap-1">
        <Paperclip class="size-4 shrink-0" aria-hidden="true" /> {{ file.name }}
      </a>
      <span v-if="version.evidence_reference">Arquivo · {{ version.evidence_reference }}</span>
    </div>
    <div>
      <h4 class="pl-k pl-muted">{{ version.kind === 'certified' ? 'Valores certificados' : 'Valores atribuídos' }}</h4>
      <div v-for="property in version.properties.map(materialProperty)" :key="property.name" class="grid gap-1 border-b border-[var(--pl-line)] py-3 sm:grid-cols-[1.3fr_1fr_1fr] sm:gap-3">
        <p class="font-medium">{{ property.name }}</p>
        <p class="pl-num">{{ property.value }} {{ property.unit }}</p>
        <p class="text-xs pl-muted"><span v-if="property.uncertainty">Incerteza {{ property.uncertainty }} {{ property.unit }}</span>
          <span v-if="property.coverage" class="block">{{ property.coverage }}</span>
          <span v-if="!property.uncertainty && !property.coverage">Incerteza não declarada</span>
        </p>
      </div>
    </div>
    <dl class="grid gap-4 sm:grid-cols-2">
      <div><dt class="pl-k pl-muted">Uso previsto</dt><dd class="mt-1 whitespace-pre-line">{{ version.intended_use }}</dd></div>
      <div><dt class="pl-k pl-muted">Conservação</dt><dd class="mt-1 whitespace-pre-line">{{ version.storage }}</dd></div>
      <div class="sm:col-span-2"><dt class="pl-k pl-muted">Rastreabilidade declarada</dt><dd class="mt-1 whitespace-pre-line">{{ version.traceability }}</dd></div>
    </dl>
    <div v-if="version.references.length" class="grid min-w-0 gap-2">
      <p class="pl-k pl-muted">Padrões de calibração associados</p>
      <Link v-for="reference in version.references" :key="reference.id" :href="reference.url" class="flex flex-wrap items-center gap-2">
        <div class="min-w-0 flex-1">
          <p class="ds-link">{{ reference.code }} · {{ reference.chain.join(' → ') || reference.number }}</p>
          <span class="text-xs pl-muted">Verificação de {{ formatDate(reference.used_on) }}</span>
        </div>
        <StatusChip v-if="reference.blocked" tone="bad">Referência suspensa</StatusChip>
        <ArrowUpRight aria-hidden="true" class="size-4" />
      </Link>
    </div>
    <div class="grid gap-2 border-t border-[var(--pl-line)] pt-3">
      <p class="text-xs pl-muted">Submissão · {{ version.author }} · {{ formatDate(version.submitted, true) }}</p>
      <div v-if="version.reviewer" class="grid gap-1">
        <p class="text-xs pl-muted">{{ version.decision === 'returned' ? 'Devolução' : 'Verificação' }} · {{ version.reviewer }} · {{ formatDate(version.reviewed, true) }}</p>
        <p class="whitespace-pre-line">{{ version.review_note }}</p>
        <details v-if="version.checks" class="mt-1 text-xs pl-muted">
          <summary class="cursor-pointer">Pontos confirmados</summary>
          <ul class="mt-2 list-disc space-y-1 pl-4"><li v-for="(text, key) in version.checks" :key="key">{{ text }}</li></ul>
        </details>
      </div>
      <div v-if="version.withdrawal" class="pl-banner pl-banner-bad grid gap-1">
        <p class="text-xs">Retirada · {{ version.withdrawal.by }} · {{ formatDate(version.withdrawal.at, true) }}</p>
        <p class="whitespace-pre-line">{{ version.withdrawal.reason }}</p>
      </div>
      <Link v-if="version.uses" class="ds-link inline-flex items-center gap-1 justify-self-start font-medium"
        :href="route('vap-inventory.reagents.consumption.index', { search: version.reference })">
        {{ counted(version.uses, 'utilização', 'utilizações') }} · {{ withUnit(version.consumed, unit) }}
        <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" />
      </Link>
    </div>
  </div>
</template>
