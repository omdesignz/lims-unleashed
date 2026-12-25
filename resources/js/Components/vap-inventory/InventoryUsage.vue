<script setup>
import { Link } from '@inertiajs/vue3'
import { withUnit } from '@/Support/inventory.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ usage: { type: Object, required: true }, showEquipment: Boolean, equipmentId: Number, originId: Number })
</script>

<template>
  <section class="pl-panel min-w-0">
    <div class="pl-panel-head flex-wrap">
      <h2 class="pl-k">Consumos associados · {{ usage.count }}</h2>
      <slot />
    </div>
    <div v-for="row in usage.rows" :key="row.id" class="pl-row flex-wrap gap-3">
      <div class="min-w-0 wrap-anywhere">
        <Link :href="route('vap-inventory.reagents.consumption.show', row.id)" class="ds-link font-medium">{{ row.name }}</Link>
        <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-[var(--pl-muted)]">
          <span>{{ formatDate(row.date) }}</span>
          <Link v-if="row.batch_id" :href="route('vap-inventory.lots.show', row.batch_id)" class="hover:underline">{{ row.batch }} · #{{ row.batch_id }}</Link>
          <span v-if="row.certificate">{{ row.certificate.number }} · v{{ row.certificate.version }}{{ row.certificate.decision === 'withdrawn' ? ' · Retirado' : '' }}</span>
          <Link v-if="showEquipment && row.equipment" :href="route('vap-inventory.items.show', row.equipment.id)" class="ds-link">{{ row.equipment.name }}</Link>
        </div>
      </div>
      <span class="pl-num">{{ withUnit(row.quantity, row.unit) }}</span>
    </div>
    <p v-if="!usage.count" class="p-4 text-sm text-[var(--pl-muted)]">Sem consumos activos registados.</p>
    <p v-else-if="usage.count > usage.rows.length" class="p-4 text-xs text-[var(--pl-muted)]">Últimos {{ usage.rows.length }} consumos. As reversões estão excluídas.</p>
    <Link v-if="usage.count && (originId || equipmentId)" class="pl-row ds-link text-sm"
      :href="route('vap-inventory.reagents.consumption.index', { origin_id: originId, equipment_id: equipmentId })">
      {{ originId ? 'Histórico de consumo desta recepção' : 'Histórico de consumo deste equipamento' }}
    </Link>
  </section>
</template>
