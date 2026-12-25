<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import { computed } from 'vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { equipmentTone } from '@/Support/equipment.mjs'

const props = defineProps({ equipment: { type: Object, required: true } })
const status = computed(() => props.equipment.status)
</script>

<template>
  <div class="pl-panel grid gap-3 p-4 text-sm sm:flex sm:items-center sm:justify-between">
    <div class="grid min-w-0 flex-1 gap-1">
      <div class="flex flex-wrap items-center gap-2">
        <strong class="wrap-anywhere">{{ equipment.internal_code || equipment.code || equipment.name }}</strong>
        <StatusChip :tone="equipmentTone(status)">{{ status.label }}</StatusChip>
      </div>
      <p v-if="!status.ready" class="pl-muted">{{ status.calibration_issue || (status.key === 'verification' ? 'Verifique o equipamento e autorize o uso antes de registar resultados.' : 'O equipamento está indisponível para registar resultados.') }}</p>
    </div>
    <Link :href="route('vap-inventory.items.show', equipment.id)" class="ds-link inline-flex items-center gap-1 justify-self-start">{{ status.key === 'verification' ? 'Verificar equipamento' : 'Ficha do equipamento' }} <ArrowUpRight class="size-4" aria-hidden="true" /></Link>
  </div>
</template>
