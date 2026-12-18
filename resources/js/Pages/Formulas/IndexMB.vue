<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import UFCCalculation from '@/Components/ufc-calculation.vue'
import WaterUncertaintyCalculator from '@/Components/water-uncertainty-calculator.vue'
import ConfidenceInterval from '@/Components/confidence-interval.vue'

defineOptions({ layout: Layout })
</script>

<template>
  <div class="pl-page">
    <PageHeader title="Ferramentas de cálculo" />
    <div class="space-y-6">
      <div class="ds-panel p-4 sm:p-6"><UFCCalculation /></div>
      <div class="ds-panel p-4 sm:p-6"><WaterUncertaintyCalculator /></div>
      <div class="ds-panel p-4 sm:p-6"><ConfidenceInterval /></div>
    </div>
  </div>
</template>
