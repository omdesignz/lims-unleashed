<script setup>
import { useId } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { place } from '@/Support/environment.mjs'

defineProps({ readings: { type: Array, default: () => [] }, blocked: Boolean })
const title = useId()
</script>

<template>
  <section v-if="readings.length || blocked" class="pl-panel min-w-0" :aria-labelledby="title">
    <div class="pl-panel-head"><h2 :id="title" class="pl-k">Desvios ambientais</h2></div>
    <p v-if="blocked && !readings.length" class="pl-banner pl-banner-warn m-4 text-sm">Há um desvio ambiental em avaliação. Consulte o responsável pela monitorização.</p>
    <Link v-for="row in readings" :key="row.id" :href="row.url" class="pl-row flex-wrap items-center gap-2 text-sm hover:bg-[var(--pl-layer)]">
      <span class="grid min-w-0 flex-1 basis-36 gap-1 wrap-anywhere"><strong>{{ place(row) }}</strong><span class="pl-muted">{{ row.reference }} · {{ formatDate(row.at, true) }}</span></span>
      <StatusChip :tone="row.pending ? 'wait' : 'neutral'">{{ row.label }}</StatusChip>
      <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
    </Link>
  </section>
</template>
