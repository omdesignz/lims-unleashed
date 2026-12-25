<script setup>
import { computed } from 'vue'
import { usePermission } from '@/Composables/usePermissions'
import { uncertaintyText } from '@/Support/certificates.mjs'

const props = defineProps({ result: { type: Object, required: true } })
const { hasPermission } = usePermission()
const uncertainty = computed(() => uncertaintyText(props.result))
const canOpen = computed(() => props.result.uncertainty_budget_id && props.result.uncertainty_version
  && hasPermission(['view_parameters', 'manage_uncertainty_sources']))
</script>

<template>
  <span class="block">
    <span class="pl-num">{{ result.value ?? '—' }}<span v-if="uncertainty.amount" class="ml-1">{{ uncertainty.amount }}</span></span>
    <span v-if="result.unit" class="ml-1 text-[var(--pl-muted)]">{{ result.unit }}</span>
    <span v-if="uncertainty.detail" class="mt-1 block text-xs text-[var(--pl-muted)]">
      {{ uncertainty.detail }}
      <a v-if="canOpen" class="ds-link ml-1" :aria-label="'Descarregar orçamento ' + uncertainty.detail"
        :href="route('uncertainty-budgets.pdf', { budget: result.uncertainty_budget_id, version: result.uncertainty_version })">PDF</a>
    </span>
    <span v-if="result.uncertainty_limitation" class="mt-1 block max-w-sm text-xs whitespace-pre-line text-[var(--pl-warn)] wrap-anywhere">
      Utilização limitada · {{ result.uncertainty_limitation }}
    </span>
  </span>
</template>
