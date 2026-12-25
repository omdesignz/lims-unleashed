<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import StatusChip from '@/Components/plano/StatusChip.vue'
import MaterialControlForm from '@/Components/vap-inventory/MaterialControlForm.vue'
import { byDepartment, materialCategories, planState } from '@/Support/rawMaterialControl.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

/** Whether each received lot of this material waits for the laboratory, and what is analysed. */
const props = defineProps({
  item: { type: Object, required: true },
  record: { type: Object, required: true },
  options: { type: Object, default: null },
})
const plan = computed(() => props.record.plan)
const state = computed(() => planState(plan.value))
const groups = computed(() => byDepartment(plan.value?.profiles))
const editing = ref(false)
const loading = ref(false)
const failed = ref(false)

function edit() {
  if (loading.value) return
  failed.value = false
  router.reload({
    only: ['rawMaterialOptions', 'rawMaterial'],
    onStart: () => { loading.value = true },
    onSuccess: () => { editing.value = Boolean(props.options) },
    onFinish: () => {
      loading.value = false
      failed.value = !editing.value
    },
  })
}
</script>

<template>
  <section class="pl-panel" aria-labelledby="material-control-title">
    <div class="pl-panel-head">
      <h2 id="material-control-title" class="pl-k">Controlo interno de lotes</h2>
      <StatusChip :tone="state.tone">{{ state.label }}</StatusChip>
    </div>
    <template v-if="plan">
      <p v-if="plan.active && !plan.complete" class="pl-banner pl-banner-warn m-4 text-sm">Os lotes ficam em quarentena, mas as amostras só podem ser registadas depois de rever o produto, os perfis e o local.</p>
      <dl class="pl-facts">
        <div class="pl-fact"><dt>Produto</dt><dd>{{ plan.product || 'Por indicar' }}</dd></div>
        <div v-for="group in groups" :key="group.department" class="pl-fact"><dt>{{ group.department }}</dt><dd>{{ group.profiles.map(profile => profile.name).join(', ') }}</dd></div>
        <div class="pl-fact"><dt>Categoria</dt><dd>{{ materialCategories[plan.material_category] }}</dd></div>
        <div class="pl-fact"><dt>Registo</dt><dd>{{ [plan.customer, plan.warehouse].filter(Boolean).join(' · ') || 'Por indicar' }}</dd></div>
      </dl>
      <p v-if="plan.sampling_notes" class="whitespace-pre-line wrap-anywhere border-t border-[var(--pl-line)] p-4 text-sm">{{ plan.sampling_notes }}</p>
      <p v-if="plan.updated_at" class="px-4 py-3 text-xs text-[var(--pl-muted)]">Actualizado em {{ formatDate(plan.updated_at, true) }}<template v-if="plan.author"> por {{ plan.author }}</template></p>
    </template>
    <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Se exigir controlo, cada lote de matéria-prima, meio de cultura ou reagente espera em quarentena pela decisão do laboratório.</p>
    <div v-if="record.editable" class="border-t border-[var(--pl-line)] p-4">
      <button type="button" class="ds-button ds-button-secondary" :disabled="loading" @click="edit">{{ loading ? 'A carregar…' : plan ? 'Alterar plano' : 'Exigir controlo' }}</button>
      <p v-if="failed" class="ds-field-error mt-2" role="alert">Não foi possível abrir o plano. Tente novamente.</p>
    </div>
    <MaterialControlForm v-if="editing && options" :item="item" :plan="plan" :options="options" @close="editing = false" />
  </section>
</template>
