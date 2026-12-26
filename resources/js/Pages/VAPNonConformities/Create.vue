<script setup>
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import PageHeader from '@/Components/plano/PageHeader.vue'
import AttachQualitySource from './AttachQualitySource.vue'
import NonConformityForm from '@/Pages/VAPNonConformities/NonConformityForm.vue'
import { sampleTimestampInput } from '@/Utils/sampleEntryForm'

const props = defineProps({
  labs: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  defaultNcNumber: { type: String, default: '' },
  // What the record it was opened from already knows: a reading, an item, a previous deviation.
  linkable: { type: Array, default: null },
  prefill: { type: Object, default: () => ({}) },
})

const initialNonConformity = computed(() => ({
  nc_number: props.defaultNcNumber,
  status: 'opened',
  severity: 'medium',
  category: 'quality',
  reported_at: sampleTimestampInput(new Date()),
  ...props.prefill,
}))
</script>

<template>
  <div class="pl-page space-y-6" data-template="form">
    <Head title="Registar não conformidade" />
    <PageHeader
      :trail="[{ title: 'Não conformidades', url: route('vap_non_conformities.index') }, { title: 'Registar' }]"
      title="Registar não conformidade"
      lede="Conte o que foi observado e indique quem trata. A investigação completa-se no dossier."
    />
    <section v-if="prefill.source?.existing" class="pl-panel space-y-3 p-5">
      <h2 class="pl-d3">Este desvio já tem um dossier</h2>
      <p class="text-sm">{{ prefill.source.label }} já tem um registo associado. Consulte o histórico antes de continuar.</p>
      <div class="flex flex-wrap gap-2">
        <Link :href="prefill.source.existing.url" class="ds-button ds-button-primary">Abrir {{ prefill.source.existing.number }}</Link>
        <Link :href="prefill.source.url" class="ds-button ds-button-ghost">{{ prefill.source.kind?.startsWith('supplier') ? 'Voltar ao fornecedor' : prefill.source.kind === 'calibration_trace' ? 'Voltar ao padrão' : prefill.source.kind === 'environmental_condition' ? 'Voltar ao desvio' : prefill.source.kind === 'proficiency_test' ? 'Voltar à ronda' : prefill.source.kind === 'audit_check' ? 'Voltar à auditoria' : prefill.source.kind === 'quality_objective' ? 'Voltar ao objectivo' : prefill.source.kind ? 'Voltar ao CQ' : 'Voltar à origem' }}</Link>
      </div>
    </section>
    <template v-else>
      <AttachQualitySource v-if="linkable && prefill.source?.kind" :source="prefill.source" :records="linkable" />
      <NonConformityForm :non-conformity="initialNonConformity" :source="prefill.source" :labs="labs" :departments="departments" :team="team" :is-editing="false" />
    </template>
  </div>
</template>
