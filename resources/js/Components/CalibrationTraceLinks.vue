<script setup>
import { useId } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ items: { type: Array, default: () => [] }, blocked: Boolean })
const title = useId()
</script>

<template>
  <section class="pl-panel min-w-0" :aria-labelledby="title">
    <div class="pl-panel-head flex-wrap">
      <h2 :id="title" class="pl-k">Rastreabilidade metrológica</h2>
      <slot />
    </div>
    <p v-if="blocked && !items.length" class="pl-banner pl-banner-warn m-4 text-sm">Há uma investigação de rastreabilidade pendente. Consulte o responsável pela metrologia.</p>
    <p v-else-if="!items.length" class="p-4 text-sm pl-muted">Se utilizou um padrão neste lote, identifique o certificado e a data de utilização.</p>
    <Link v-for="row in items" :key="(row.issue || 'use') + row.id" :href="row.url" class="pl-row flex-wrap items-center gap-2 text-sm hover:bg-[var(--pl-layer)]">
      <span class="grid min-w-0 flex-1 basis-36 gap-1 wrap-anywhere">
        <strong>{{ [row.issue, row.code, row.number].filter(Boolean).join(' · ') }}</strong>
        <span v-if="row.used_on" class="pl-muted">{{ formatDate(row.used_on) }} · {{ row.operator }} · {{ row.purpose }}</span>
      </span>
      <StatusChip v-if="row.issue" :tone="row.pending ? 'wait' : 'neutral'">{{ row.label }}</StatusChip>
      <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
    </Link>
  </section>
</template>
