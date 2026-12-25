<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import SlideOver from '@/Components/slide-over.vue'
import MaterialCertificateDetails from './MaterialCertificateDetails.vue'
import { certificateDecision, materialLimit } from '@/Support/referenceMaterials.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  record: { type: Object, required: true }, lot: { type: Object, required: true }, withdraw: Boolean,
  revision: { type: String, required: true }, today: { type: String, required: true },
})
const emit = defineEmits(['close'])
const version = props.record.versions[0]
const limit = materialLimit(props.lot, version.expires_on)
const blocked = computed(() => limit < props.today || version.references.some(reference => reference.blocked)
  || props.lot.release_state !== 'held' || props.lot.archived)
const form = useForm({
  revision: props.revision, context_lab_id: props.record.lab,
  decision: props.withdraw ? 'withdrawn' : blocked.value ? 'returned' : 'approved',
  review_note: '', release: false, ...Object.fromEntries(Object.keys(props.record.checks).map(key => [key, false])),
})
const approving = computed(() => form.decision === 'approved')
const confirmed = computed(() => Object.keys(props.record.checks).every(key => form[key]))
const label = computed(() => props.withdraw ? 'Retirar e suspender' : !approving.value ? 'Devolver para correcção'
  : form.release ? 'Verificar e libertar' : 'Confirmar verificação')
function submit() {
  if (form.processing || (approving.value && (!confirmed.value || blocked.value))) return
  form.transform(data => certificateDecision(data, props.record.checks))
    .post(route('vap-inventory.reference-materials.review', [props.lot.id, version.id]), {
      preserveScroll: true, onSuccess: () => emit('close'),
    })
}
</script>

<template>
  <SlideOver :title="withdraw ? 'Retirar certificado' : 'Verificar documento'" :description="lot.item.name + ' · Lote ' + lot.batch_number"
    :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="material-review" class="grid min-w-0 gap-5 p-5 sm:p-7" @submit.prevent="submit">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="pl-d3 wrap-anywhere">{{ version.number }} · v{{ version.version }}</h3>
          <p class="text-sm pl-muted">Recepção · {{ formatDate(lot.received_date) }}</p>
        </div>
        <div v-if="withdraw" class="pl-banner pl-banner-bad grid gap-2 text-sm" role="alert">
          <p>Esta versão será retirada de uso. Todas as parcelas do lote e as preparações dependentes ficarão em quarentena. Os controlos afectados terão de ser revistos.</p>
          <p v-if="record.exposure" class="font-medium">
            {{ counted(record.exposure.preparations, 'preparação', 'preparações') }}
            <template v-if="record.exposure.controls !== null"> · {{ counted(record.exposure.controls, 'controlo interno', 'controlos internos') }}</template>
          </p>
        </div>
        <MaterialCertificateDetails :version="version" :unit="lot.item.unit" />

        <template v-if="!withdraw">
          <div class="grid min-w-0 gap-3 border-t border-[var(--pl-line)] pt-5">
            <h3 class="font-semibold">Decisão</h3>
            <p v-if="blocked" class="pl-banner pl-banner-warn text-sm">O lote ou o documento não está apto. Confira a validade, o estado do lote e as referências associadas.</p>
            <div class="pl-segmented flex-wrap justify-self-start" role="group" aria-label="Decisão sobre o documento">
              <button type="button" :aria-pressed="approving" :disabled="blocked" @click="form.decision = 'approved'">Verificar</button>
              <button type="button" :aria-pressed="!approving" @click="form.decision = 'returned'">Devolver</button>
            </div>
          </div>
          <div v-if="approving" class="grid min-w-0 gap-3 text-sm">
            <label v-for="(text, key) in record.checks" :key="key" class="flex items-start gap-3">
              <CheckboxInput v-model="form[key]" class="ds-checkbox mt-0.5 shrink-0" />
              <span>{{ text }}</span>
            </label>
            <div class="pl-banner grid gap-2">
              <label v-if="record.canRelease" class="flex items-start gap-3 font-medium">
                <CheckboxInput v-model="form.release" class="ds-checkbox mt-0.5 shrink-0" />
                Libertar o lote após a verificação
              </label>
              <p v-if="form.release">O lote ficará disponível até {{ formatDate(limit) }}. A decisão abrange todas as parcelas desta recepção.</p>
              <p v-else>A verificação fica registada. O lote mantém-se em quarentena até à libertação no inventário.</p>
            </div>
          </div>
        </template>

        <BaseTextarea v-model="form.review_note" :label="withdraw ? 'Motivo da retirada e impacto' : approving ? 'Fundamento da decisão' : 'Correcções necessárias'"
          required minlength="5" maxlength="2000" :rows="3" :error="form.errors.review_note" />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex w-full flex-wrap items-center justify-end gap-3">
        <p v-if="form.hasErrors" role="alert" class="ds-field-error mr-auto min-w-0 wrap-anywhere">{{ Object.values(form.errors)[0] }}</p>
        <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button form="material-review" type="submit" class="ds-button" :class="withdraw ? 'ds-button-danger' : 'ds-button-primary'"
          :disabled="form.processing || (approving && (!confirmed || blocked))">{{ label }}</button>
      </div>
    </template>
  </SlideOver>
</template>
