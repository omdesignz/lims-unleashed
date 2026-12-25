<script setup>
import { ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { withUnit } from '@/Support/inventory.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

/** Received lots of controlled materials that still have no sample. */
defineProps({ record: { type: Object, required: true }, canRegister: Boolean })
const busy = ref(null)
const error = ref('')

function register(lot) {
  if (busy.value) return
  busy.value = lot.id
  error.value = ''
  router.post(route('vap-inventory.lots.samples', lot.id), {}, {
    preserveScroll: true,
    onError: errors => { error.value = `Lote ${lot.number}: ${Object.values(errors)[0]}` },
    onFinish: () => { busy.value = null },
  })
}
</script>

<template>
  <section class="pl-panel" aria-labelledby="awaiting-lots-title">
    <div class="pl-panel-head">
      <h2 id="awaiting-lots-title" class="pl-k">Lotes sem amostras de controlo</h2>
      <span class="pl-num text-sm">{{ record.total }}</span>
    </div>
    <p v-if="error" class="ds-field-error px-4 pt-3" role="alert">{{ error }}</p>
    <div v-for="lot in record.lots" :key="lot.id" class="pl-row flex-wrap text-sm">
      <span class="min-w-0 wrap-anywhere">
        <Link v-if="lot.url" class="ds-link font-medium" :href="lot.url">{{ lot.item }} · Lote {{ lot.number }}</Link>
        <span v-else class="font-medium">{{ lot.item }} · Lote {{ lot.number }}</span>
        <span class="block text-xs text-[var(--pl-muted)]">{{ withUnit(lot.quantity, lot.unit) }} em quarentena · Recebido a {{ formatDate(lot.received_date) }}</span>
      </span>
      <button v-if="canRegister" type="button" class="ds-button ds-button-secondary" :disabled="busy !== null" :aria-label="'Registar amostras do lote ' + lot.number" @click="register(lot)">
        {{ busy === lot.id ? 'A registar…' : 'Registar amostras' }}
      </button>
    </div>
    <p v-if="record.total > record.lots.length" class="px-4 py-3 text-xs text-[var(--pl-muted)]">E mais {{ counted(record.total - record.lots.length, 'lote') }}, por ordem de recepção.</p>
  </section>
</template>
