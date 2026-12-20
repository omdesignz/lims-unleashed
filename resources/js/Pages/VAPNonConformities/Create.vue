<script setup>
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NonConformityForm from '@/Pages/VAPNonConformities/NonConformityForm.vue'
import { sampleTimestampInput } from '@/Utils/sampleEntryForm'

const props = defineProps({
  labs: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  defaultNcNumber: { type: String, default: '' },
  // What the record it was opened from already knows: a reading, an item, a previous deviation.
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
    <NonConformityForm :non-conformity="initialNonConformity" :source="prefill.source" :labs="labs" :departments="departments" :team="team" :is-editing="false" />
  </div>
</template>
