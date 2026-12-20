<script setup>
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NonConformityForm from '@/Pages/VAPNonConformities/NonConformityForm.vue'
import NonConformityObservations from '@/Pages/VAPNonConformities/NonConformityObservations.vue'
import { stageOf, stages } from '@/Support/nonConformity.mjs'

const props = defineProps({
  nonConformity: { type: Object, required: true },
  labs: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
})

const stage = computed(() => stages[stageOf(props.nonConformity)])
</script>

<template>
  <div class="pl-page space-y-6" data-template="form">
    <Head title="Editar não conformidade" />
    <PageHeader
      :trail="[{ title: 'Não conformidades', url: route('vap_non_conformities.index') }, { title: nonConformity.nc_number, url: route('vap_non_conformities.show', nonConformity.id) }, { title: 'Editar' }]"
      :title="nonConformity.title"
      :lede="`${nonConformity.nc_number} · o dossier guarda cada alteração no histórico.`"
    >
      <template #badges><StatusChip :tone="stage.tone">{{ stage.label }}</StatusChip></template>
    </PageHeader>

    <NonConformityObservations v-if="nonConformity.status === 'closed'" :record="nonConformity" />
    <NonConformityForm v-else :non-conformity="nonConformity" :labs="labs" :departments="departments" :team="team" :is-editing="true" />
  </div>
</template>
