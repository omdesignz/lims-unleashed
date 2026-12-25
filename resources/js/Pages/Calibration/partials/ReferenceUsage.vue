<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { jobStages } from '@/Support/calibrationJobs.mjs'
import { decisionLabel, decisionTone, usageFor } from '@/Support/calibrationTrace.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  primary: { type: Number, required: true },
  usage: { type: Object, required: true },
  jobs: { type: Array, required: true },
  decisions: { type: Object, required: true },
})
const records = computed(() => usageFor(props.usage, props.jobs, props.primary))
const count = computed(() => Object.values(records.value).reduce((total, items) => total + items.length, 0))
const versions = { issued: 'Emitido', voided: 'Anulado', replaced: 'Substituído' }
</script>

<template>
  <section class="pl-panel" aria-labelledby="trace-uses">
    <div class="pl-panel-head flex-wrap"><h2 id="trace-uses" class="font-semibold">Onde foi usado</h2><span class="text-sm pl-muted">{{ counted(count, 'registo') }}</span></div>
    <div class="divide-y divide-[var(--pl-line)] text-sm">
      <div v-if="records.children.length" class="grid gap-3 p-4">
        <h3 class="font-medium">Certificados dependentes</h3>
        <div v-for="row in records.children" :key="row.id" class="flex flex-wrap items-center justify-between gap-2">
          <Link class="ds-link" :href="row.url">{{ row.code }} · {{ row.number }}</Link>
          <StatusChip :tone="decisionTone(row)">{{ decisionLabel(row, decisions) }}</StatusChip>
        </div>
      </div>
      <div v-if="records.jobs.length" class="grid gap-4 p-4">
        <h3 class="font-medium">Ordens de calibração</h3>
        <div v-for="job in records.jobs" :key="job.id" class="grid min-w-0 gap-1 wrap-anywhere">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <Link :href="route('calibration.jobs.show', job.id)" class="ds-link">{{ job.number }} · {{ job.instrument }}</Link>
            <StatusChip :tone="job.certificate?.held ? 'bad' : jobStages[job.status]?.tone">{{ job.certificate?.held ? 'Em análise' : jobStages[job.status]?.label }}</StatusChip>
          </div>
          <p class="pl-muted">{{ job.customer || 'Equipamento próprio' }}<span v-if="job.calibrated_at"> · {{ formatDate(job.calibrated_at) }}</span></p>
          <p v-for="version in job.versions" :key="version.id" class="pl-num text-xs">{{ version.number }} · {{ job.certificate?.id === version.id && job.certificate.held ? 'Rastreabilidade suspensa' : versions[version.status] }} · {{ formatDate(version.used_on) }}<span v-if="version.purpose"> · {{ version.purpose }}</span></p>
        </div>
      </div>
      <div v-for="group in ['equipment', 'materials', 'reagents', 'lots'].filter(key => records[key]?.length)" :key="group" class="grid gap-3 p-4">
        <h3 class="font-medium">{{ ({ lots: 'Lotes de CQ interno', equipment: 'Calibrações de equipamento', materials: 'Materiais de referência', reagents: 'Preparações de reagentes' })[group] }}</h3>
        <div v-for="(row, index) in records[group]" :key="index" class="min-w-0 wrap-anywhere">
          <Link class="ds-link" :href="row.url">{{ [row.code, row.name].filter(Boolean).join(' · ') }}</Link>
          <p class="mt-1 text-xs pl-muted">{{ [formatDate(row.used_on), row.purpose, row.number].filter(Boolean).join(' · ') }}</p>
        </div>
      </div>
      <p v-if="!count" class="p-4 pl-muted">Não há utilizações registadas neste certificado.</p>
    </div>
  </section>
</template>
