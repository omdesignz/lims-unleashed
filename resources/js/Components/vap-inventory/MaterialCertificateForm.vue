<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Plus, X } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import SlideOver from '@/Components/slide-over.vue'
import CalibrationReferencePicker from '@/Components/CalibrationReferencePicker.vue'
import { certificateDraft, matchingLot, materialLimit, materialProperty } from '@/Support/referenceMaterials.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  record: { type: Object, required: true }, lot: { type: Object, required: true },
  revision: { type: String, required: true }, today: { type: String, required: true },
})
const emit = defineEmits(['close'])
const previous = props.record.versions[0]
const form = useForm(certificateDraft(previous, props.record.lab, props.revision))
const certified = computed(() => form.kind === 'certified')
const matches = computed(() => matchingLot(props.lot, form.producer_lot))
const limit = computed(() => materialLimit(props.lot, form.expires_on))
const propertyError = (i, key) => form.errors['properties.' + i + '.' + key]
function submit() {
  if (form.processing || !matches.value) return
  form.post(route('vap-inventory.reference-materials.submit', props.lot.id), {
    preserveScroll: true, onSuccess: () => emit('close'),
  })
}
</script>

<template>
  <SlideOver :title="previous ? 'Submeter nova versão' : 'Registar certificado'" :description="lot.item.name + ' · Lote ' + lot.batch_number"
    :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="material-certificate" class="grid min-w-0 gap-6 p-5 sm:p-7" @submit.prevent="submit">
        <div v-if="previous" class="pl-banner pl-banner-warn grid gap-2 text-sm wrap-anywhere">
          <p>{{ previous.label }} · {{ previous.withdrawal?.reason || previous.review_note }}</p>
          <p>A versão anterior fica no histórico. Confirme o documento e volte a seleccionar os padrões aplicáveis.</p>
        </div>
        <section class="pl-form-grid">
          <h3 class="pl-span-2 font-semibold">Identificação do documento</h3>
          <BaseSelect v-model="form.kind" label="Tipo de material" required :error="form.errors.kind">
            <option value="certified">Material de referência certificado</option>
            <option value="reference">Material de referência</option>
          </BaseSelect>
          <BaseInput v-model="form.number" label="Número do documento" maxlength="120" required :error="form.errors.number" />
          <BaseInput v-model="form.producer" label="Produtor" maxlength="200" required :error="form.errors.producer" />
          <BaseInput v-model="form.producer_lot" label="Lote no documento" maxlength="120" required
            :hint="'Recebido · ' + lot.batch_number" :error="!matches ? 'O número difere do lote recebido.' : form.errors.producer_lot" />
          <DateTimePicker v-model="form.issued_on" type="date" label="Emissão" :max="today" required :error="form.errors.issued_on" />
          <DateTimePicker v-model="form.expires_on" type="date" label="Validade do documento" :min="today" required :error="form.errors.expires_on"
            :hint="limit ? 'O lote poderá ser utilizado até ' + formatDate(limit) + ', após libertação.' : ''" />
          <BaseInput v-model="form.matrix" label="Matriz ou suporte" maxlength="200" required :error="form.errors.matrix" />
          <BaseInput v-model="form.storage" label="Conservação" maxlength="500" required :error="form.errors.storage" />
          <div class="pl-span-2"><BaseTextarea v-model="form.intended_use" label="Uso previsto no laboratório" :rows="2" maxlength="1000" required :error="form.errors.intended_use" /></div>
        </section>

        <section class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold">{{ certified ? 'Valores certificados' : 'Valores atribuídos' }}</h3>
            <button type="button" class="ds-button ds-button-secondary" :disabled="form.properties.length >= 100" @click="form.properties.push(materialProperty())">
              <Plus aria-hidden="true" /> Adicionar propriedade
            </button>
          </div>
          <p class="text-sm pl-muted">Transcreva os valores do documento. Indique a incerteza na mesma unidade do valor.</p>
          <fieldset v-for="(row, i) in form.properties" :key="i" class="grid min-w-0 grid-cols-2 items-start gap-3 sm:grid-cols-6 [&+fieldset]:border-t [&+fieldset]:border-[var(--pl-line)] [&+fieldset]:pt-4">
            <legend class="sr-only">Propriedade {{ i + 1 }}</legend>
            <div class="col-span-2 sm:col-span-3"><BaseInput v-model="row.name" label="Propriedade" maxlength="150" required :error="propertyError(i, 'name')" /></div>
            <div class="sm:col-span-2"><BaseInput v-model="row.value" label="Valor" inputmode="decimal" maxlength="48" required :error="propertyError(i, 'value')" /></div>
            <BaseInput v-model="row.unit" label="Unidade" maxlength="60" required :error="propertyError(i, 'unit')" />
            <div class="sm:col-span-2"><BaseInput v-model="row.uncertainty" label="Incerteza" inputmode="decimal" maxlength="48" :required="certified" :error="propertyError(i, 'uncertainty')" /></div>
            <div class="col-span-2 sm:col-span-3"><BaseInput v-model="row.coverage" label="Factor ou intervalo de cobertura" maxlength="120" :required="certified" :error="propertyError(i, 'coverage')" /></div>
            <button v-if="form.properties.length > 1" type="button" class="ds-button ds-button-quiet self-end justify-self-start" :aria-label="'Remover propriedade ' + (i + 1)" @click="form.properties.splice(i, 1)">
              <X aria-hidden="true" /><span class="sm:sr-only">Remover</span>
            </button>
          </fieldset>
        </section>

        <section class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-5">
          <h3 class="font-semibold">Rastreabilidade e evidência</h3>
          <BaseTextarea v-model="form.traceability" label="Rastreabilidade declarada pelo produtor" :rows="3" required minlength="5" maxlength="2000"
            placeholder="Identifique a referência e a cadeia descritas no documento." :error="form.errors.traceability" />
          <CalibrationReferencePicker v-if="record.trace" v-model="form.reference_ids" :date="today"
            title="Padrões usados na verificação de hoje (opcional)" :error="form.errors.reference_ids" />
          <p class="text-sm pl-muted">Anexe o documento ou indique onde está guardado no arquivo controlado.</p>
          <div class="pl-form-grid">
            <label class="ds-field-label block min-w-0">Documento do produtor
              <FileInput accept=".pdf,.jpg,.jpeg,.png" class="mt-2 block w-full min-w-0 text-sm file:mr-3 file:cursor-pointer file:rounded-md file:border file:border-[var(--pl-line)] file:px-3 file:py-2"
                @change="form.attachment = $event.target.files[0] ?? null" />
              <span class="mt-1 block text-xs font-normal pl-muted">PDF, JPG ou PNG até 10 MB</span>
              <span v-if="form.errors.attachment" class="ds-field-error">{{ form.errors.attachment }}</span>
            </label>
            <BaseInput v-model="form.evidence_reference" label="Referência de arquivo" maxlength="255" :required="!form.attachment" :error="form.errors.evidence_reference" />
          </div>
        </section>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex w-full flex-wrap items-center justify-end gap-3">
        <p v-if="form.hasErrors" role="alert" class="ds-field-error mr-auto min-w-0 wrap-anywhere">{{ Object.values(form.errors)[0] }}</p>
        <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button form="material-certificate" type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !matches">Enviar para verificação</button>
      </div>
    </template>
  </SlideOver>
</template>
