<script setup>
import { Link, useForm } from '@inertiajs/vue3'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { controlState, sampleState } from '@/Support/rawMaterialControl.mjs'

/** The internal samples that decide whether this lot may be used. */
const props = defineProps({
  control: { type: Object, required: true },
  root: { type: Number, required: true },
  itemId: { type: Number, required: true },
})
const form = useForm({})
function register() {
  if (!form.processing) form.post(route('vap-inventory.lots.samples', props.root), { preserveScroll: true })
}
</script>

<template>
  <section class="pl-panel" aria-labelledby="lot-control-title">
    <div class="pl-panel-head">
      <h2 id="lot-control-title" class="pl-k">Controlo interno do lote</h2>
      <StatusChip :tone="controlState(control).tone">{{ controlState(control).label }}</StatusChip>
    </div>
    <component :is="sample.url ? Link : 'div'" v-for="sample in control.samples" :key="sample.id" :href="sample.url || undefined"
      class="pl-row flex-wrap" :class="{ 'hover:bg-[var(--pl-layer)]': sample.url }">
      <span class="min-w-0"><span class="pl-num font-medium" :class="{ 'ds-link': sample.url }">{{ sample.code }}</span><span class="block text-xs text-[var(--pl-muted)]">{{ sample.department || 'Sem departamento' }}</span></span>
      <StatusChip :tone="sampleState(sample).tone">{{ sampleState(sample).label }}</StatusChip>
    </component>
    <p v-if="!control.samples.length" class="p-4 text-sm text-[var(--pl-muted)]">Ainda não há amostras deste lote.</p>
    <p v-if="control.notes && control.missing" class="whitespace-pre-line wrap-anywhere border-t border-[var(--pl-line)] p-4 text-sm">{{ control.notes }}</p>
    <p v-if="!control.plan_ready && (control.missing || !control.samples.length)" class="border-t border-[var(--pl-line)] p-4 text-sm">
      O plano deste material está incompleto. <Link class="ds-link" :href="route('vap-inventory.items.show', itemId)">Rever o plano</Link>
    </p>
    <div v-else-if="control.can_register" class="grid justify-items-start gap-2 border-t border-[var(--pl-line)] p-4">
      <button type="button" class="ds-button ds-button-primary" :disabled="form.processing" @click="register">
        {{ form.processing ? 'A registar…' : control.missing === 1 ? 'Registar amostra' : 'Registar ' + control.missing + ' amostras' }}
      </button>
      <p v-for="error in form.errors" :key="error" class="ds-field-error" role="alert">{{ error }}</p>
    </div>
  </section>
</template>
