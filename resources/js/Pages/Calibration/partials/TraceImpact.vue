<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { counted } from '@/Utils/presentation.mjs'

const props = defineProps({ issue: { type: Object, required: true } })
const labels = {
  jobs: ['ordem', 'ordens'],
  issued: ['certificado emitido', 'certificados emitidos'],
  equipment: ['equipamento'],
  results: ['resultado'],
  materials: ['material de referência', 'materiais de referência'],
  reagents: ['preparação de reagente', 'preparações de reagentes'],
  lots: ['lote de CQ', 'lotes de CQ'],
}
const impact = computed(() => Object.entries(labels)
  .filter(([key]) => props.issue.counts[key] != null)
  .map(([key, names]) => counted(props.issue.counts[key], ...names)).join(' · '))
const records = computed(() => [...props.issue.equipment, ...(props.issue.materials ?? []), ...(props.issue.reagents ?? []), ...props.issue.lots])
const label = item => [item.code, item.name, item.status].filter(Boolean).join(' · ')
</script>

<template>
  <div class="grid min-w-0 gap-2">
    <h3 class="font-semibold">Impacto na abertura</h3>
    <p>{{ impact }}</p>
    <ul v-if="records.length" class="grid gap-1">
      <li v-for="(item, index) in records" :key="item.url ?? index" class="wrap-anywhere">
        <Link v-if="item.url" :href="item.url" class="ds-link">{{ label(item) }}</Link>
        <span v-else class="pl-muted">{{ label(item) }}</span>
      </li>
    </ul>
  </div>
</template>
