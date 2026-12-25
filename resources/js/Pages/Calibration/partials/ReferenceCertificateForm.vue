<script setup>
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Plus, Trash2 } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import CalibrationReferencePicker from '@/Components/CalibrationReferencePicker.vue'
import SlideOver from '@/Components/slide-over.vue'
import { blankPoint, certificateDraft, pastedPoints, publishedSeries } from '@/Support/calibrationTrace.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  standard: { type: Object, required: true },
  existing: { type: Object, default: null },
  previous: { type: Object, default: null },
  lab: { type: Number, required: true },
  today: { type: String, required: true },
  sources: { type: Array, required: true },
  origins: { type: Object, required: true },
})
const emit = defineEmits(['close', 'saved'])
const paper = useForm({
  context_lab_id: props.lab, revision: props.existing?.revision ?? props.standard.revision,
  ...certificateDraft(props.existing, props.previous),
})
const isSet = computed(() => props.standard.kind === 'set')
const internal = computed(() => paper.origin === 'internal')
const options = computed(() => props.sources.map(item => ({ value: item.id, label: item.number + ' · ' + formatDate(item.calibrated_at), item })))
function applySeries(group) {
  Object.assign(paper, publishedSeries(group))
  paper.clearErrors()
}
const selected = computed({
  get: () => options.value.find(item => item.value === paper.source_certificate_id) ?? null,
  set: value => {
    paper.source_certificate_id = value?.value ?? null
    applySeries(value?.item.groups.length === 1 ? value.item.groups[0] : null)
    for (const key of ['number', 'issuer', 'calibrated_at', 'due_at', 'method']) paper[key] = value?.item[key] ?? ''
  },
})
watch(() => paper.origin, (value, previous) => {
  paper.clearErrors()
  paper.parent_ids = []
  if (value === 'internal' || previous === 'internal') {
    selected.value = null
    paper.accreditation = ''
  }
})
const addRow = () => paper.values.push(blankPoint())
const pasteError = ref('')
function pasteRows(event, index) {
  pasteError.value = ''
  const input = event.clipboardData?.getData('text') ?? ''
  if (!input.includes('\t')) return
  event.preventDefault()
  try {
    const rows = pastedPoints(input, isSet.value)
    if (index + rows.length > 200) throw new Error('Pode incluir até 200 pontos por certificado.')
    paper.values.splice(index, rows.length, ...rows)
  } catch (error) {
    pasteError.value = error.message
  }
}
function submit() {
  const name = props.existing ? 'update' : 'store'
  const params = props.existing ? [props.standard.id, props.existing.id] : props.standard.id
  paper.transform(data => ({
    ...data, ...(props.existing ? { _method: 'put' } : {}),
    source_certificate_id: internal.value ? data.source_certificate_id : null,
    reference: data.origin === 'external' ? data.reference : null, parent_ids: data.origin === 'comparison' ? data.parent_ids : [],
  })).post(route('calibration.standards.certificates.' + name, params), {
    preserveScroll: true, onSuccess: () => emit('saved', paper.number),
  })
}
</script>

<template>
  <SlideOver :title="existing ? 'Corrigir certificado' : 'Juntar certificado'" :description="standard.code + ' · ' + standard.name" :disabled="paper.processing" @closed="emit('close')">
    <template #content>
      <form id="standard-certificate" class="grid gap-7 px-5 py-5 sm:px-7" @submit.prevent="submit">
        <p v-if="paper.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(paper.errors)[0] }}</p>
        <p v-if="existing?.review_note" class="pl-banner pl-banner-warn text-sm">Pedido de correcção · {{ existing.review_note }}</p>
        <div class="pl-form-grid">
          <h3 class="pl-span-2 font-semibold">Origem da calibração</h3>
          <BaseSelect v-model="paper.origin" label="Origem" required :error="paper.errors.origin">
            <option v-for="(label, key) in origins" :key="key" :value="key" :disabled="key === 'internal' && !sources.length">{{ label }}</option>
          </BaseSelect>
          <div v-if="internal" class="min-w-0">
            <Combobox v-model="selected" title-label="Certificado emitido" :options="options" required placeholder="Escolher certificado" :has-error="Boolean(paper.errors.source_certificate_id)" />
            <p v-if="paper.errors.source_certificate_id" class="ds-field-error" role="alert">{{ paper.errors.source_certificate_id }}</p>
          </div>
          <BaseInput v-else v-model="paper.number" label="N.º do certificado" maxlength="120" required :error="paper.errors.number" />
          <p v-if="!sources.length && !internal" class="pl-span-2 text-xs pl-muted">Para importar uma calibração interna, associe o equipamento e confirme o tipo, a unidade e a série no certificado emitido.</p>
          <div v-if="internal && selected" class="pl-span-2 pl-banner text-sm">
            <div class="min-w-0 wrap-anywhere"><p>{{ paper.issuer }} · {{ selected.item.parents.join(', ') }}</p>
              <a :href="route('calibration.certificates.pdf', selected.value)" target="_blank" rel="noopener" class="ds-link">Consultar original e conferir os pontos</a>
            </div>
          </div>
          <BaseInput v-if="!internal" v-model="paper.issuer" label="Laboratório que calibrou" required maxlength="200" :error="paper.errors.issuer" />
          <BaseInput v-if="!internal" v-model="paper.accreditation" label="Referência de acreditação" maxlength="120" :error="paper.errors.accreditation" />
          <BaseInput v-model="paper.calibrated_at" type="date" label="Calibrado em" :disabled="internal" :max="today" required :error="paper.errors.calibrated_at" />
          <BaseInput v-model="paper.due_at" type="date" label="Válido até" :min="paper.calibrated_at" :max="selected?.item.due_at ?? undefined" required :error="paper.errors.due_at" />
          <BaseInput v-model="paper.method" class="pl-span-2" label="Método ou procedimento" required maxlength="255" :error="paper.errors.method" />
          <BaseTextarea v-if="paper.origin === 'external'" v-model="paper.reference" class="pl-span-2" label="Referência declarada pelo emissor" required :rows="2"
            placeholder="Identifique a referência e a cadeia descritas no certificado de origem." maxlength="500" :error="paper.errors.reference" />
          <CalibrationReferencePicker v-if="paper.origin === 'comparison'" v-model="paper.parent_ids" class="pl-span-2" :date="paper.calibrated_at" :exclude="standard.id" :discipline="standard.discipline" :unit="standard.unit"
            title="Certificados dos padrões de origem" :error="paper.errors.parent_ids" required />
        </div>
        <div class="pl-form-grid border-t border-[var(--pl-line)] pt-5">
          <h3 class="pl-span-2 font-semibold">Dados metrológicos</h3>
          <div v-if="internal && selected" class="pl-span-2 grid min-w-0 gap-2 text-sm">
            <p v-if="!selected.item.groups.length" class="ds-field-error">O certificado não contém pontos utilizáveis. Confirme a emissão no laboratório.</p>
            <template v-else>
              <p>{{ selected.item.adjusted ? 'Valores após o ajuste.' : 'Valores do certificado interno.' }} {{ isSet ? 'Cada nominal conserva o valor medido.' : 'A indicação é associada ao valor de referência.' }} Retire os pontos que não se aplicam.</p>
              <p v-if="selected.item.groups.length > 1" class="text-xs pl-muted">Escolha uma série com o mesmo factor de expansão. Uma nova escolha substitui a tabela.</p>
              <div class="flex flex-wrap gap-2">
                <button v-for="group in selected.item.groups" :key="group.direction + group.coverage_factor" type="button" class="ds-button ds-button-secondary" @click="applySeries(group)">
                  {{ selected.item.groups.length === 1 ? 'Repor' : group.direction + ' ·' }} {{ counted(group.values.length, 'ponto') }} · k = {{ String(group.coverage_factor).replace('.', ',') }}
                </button>
              </div>
            </template>
          </div>
          <BaseInput v-model="paper.coverage_factor" :disabled="internal" label="Factor de expansão k" inputmode="decimal" required :error="paper.errors.coverage_factor" />
          <BaseInput v-model="paper.drift" :label="'Deriva, ' + standard.unit" inputmode="decimal" required :error="paper.errors.drift" hint="Use o valor avaliado pelo laboratório." />
        </div>
          <section aria-labelledby="paper-values">
            <div class="flex flex-wrap items-center justify-between gap-3"><h3 id="paper-values" class="font-semibold">Valores, {{ standard.unit }}</h3><p v-if="!internal" class="text-xs text-[var(--pl-muted)]">Cole {{ isSet ? 'três colunas ou quatro com marca' : 'três colunas' }} a partir do nominal.</p></div>
            <p v-if="pasteError" class="ds-field-error mt-2" role="alert">{{ pasteError }}</p>
            <p v-if="paper.errors.values" class="ds-field-error" role="alert">{{ paper.errors.values }}</p>
            <div class="paper-grid mt-3" :data-set="isSet || undefined" role="group" aria-label="Valores certificados">
              <span>{{ internal && !isSet ? 'Indicação' : 'Nominal' }}</span><span v-if="isSet">Marca</span><span>{{ internal && !isSet ? 'Referência' : 'Valor' }}</span><span>Incerteza U</span><span />
              <div v-for="(row, index) in paper.values" :key="index" class="paper-row">
                <div class="paper-wide flex items-center justify-between gap-2 min-[561px]:hidden">
                  <strong class="text-sm">Ponto {{ index + 1 }}</strong>
                  <button type="button" class="ds-icon-button" :aria-label="'Retirar a linha ' + (index + 1)" :disabled="paper.values.length === 1" @click="paper.values.splice(index, 1)"><Trash2 aria-hidden="true" /></button>
                </div>
                <label class="paper-field"><span>{{ internal && !isSet ? 'Indicação' : 'Nominal' }}</span><BaseInput v-model="row.nominal" :disabled="internal" class="pl-num" inputmode="decimal" required :aria-label="`Nominal ${index + 1}`" :aria-invalid="Boolean(paper.errors[`values.${index}.nominal`])" @paste="pasteRows($event, index)" /></label>
                <label v-if="isSet" class="paper-field"><span>Marca</span><BaseInput v-model="row.mark" class="pl-num" placeholder="*" maxlength="10" :aria-label="`Marca ${index + 1}`" /></label>
                <label class="paper-field"><span>{{ internal && !isSet ? 'Referência' : 'Valor' }}</span><BaseInput v-model="row.value" :disabled="internal" class="pl-num" inputmode="decimal" required :aria-label="`Valor certificado ${index + 1}`" :aria-invalid="Boolean(paper.errors[`values.${index}.value`])" /></label>
                <label class="paper-field"><span>Incerteza U</span><BaseInput v-model="row.uncertainty" :disabled="internal" class="pl-num" inputmode="decimal" required :aria-label="`Incerteza ${index + 1}`" :aria-invalid="Boolean(paper.errors[`values.${index}.uncertainty`])" /></label>
                <button type="button" class="ds-icon-button max-[560px]:hidden" :aria-label="`Retirar a linha ${index + 1}`" :disabled="paper.values.length === 1" @click="paper.values.splice(index, 1)"><Trash2 aria-hidden="true" /></button>
                <p v-for="message in [paper.errors[`values.${index}.nominal`], paper.errors[`values.${index}.mark`], paper.errors[`values.${index}.value`], paper.errors[`values.${index}.uncertainty`]].filter(Boolean)" :key="message" class="ds-field-error paper-wide" role="alert">{{ message }}</p>
              </div>
            </div>
            <button v-if="!internal" type="button" :disabled="paper.values.length >= 200" class="ds-button ds-button-ghost mt-3" @click="addRow"><Plus aria-hidden="true" /> Mais um valor</button>
            <p v-if="isSet" class="mt-2 text-xs text-[var(--pl-muted)]">Use a marca quando houver duas peças iguais, como 20 g e 20* g.</p>
          </section>

        <div class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-5">
          <h3 class="font-semibold">Evidência</h3>
          <p class="text-sm pl-muted">{{ internal ? 'O certificado interno fica ligado a esta versão.' : 'Anexe o documento ou indique a localização da cópia controlada.' }} {{ existing ? 'Os anexos anteriores ficam no histórico.' : '' }}</p>
          <BaseInput v-model="paper.evidence_reference" label="Localização da cópia controlada" maxlength="255" :error="paper.errors.evidence_reference" />
          <label class="ds-field-label">Documento de origem · PDF, JPG ou PNG até 10 MB
            <FileInput class="mt-2 block w-full min-w-0 text-sm file:mr-3 file:cursor-pointer file:rounded-md file:border file:border-[var(--pl-line)] file:px-3 file:py-2" accept=".pdf,.jpg,.jpeg,.png" @change="paper.attachment = $event.target.files?.[0] ?? null" />
          </label>
          <p v-if="paper.errors.attachment" class="ds-field-error" role="alert">{{ paper.errors.attachment }}</p>
          <BaseTextarea v-model="paper.notes" label="Observações sobre a utilização e a deriva" :rows="2" :error="paper.errors.notes" maxlength="4000" />
        </div>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="paper.processing" @click="emit('close')">Voltar</button>
        <button type="submit" form="standard-certificate" class="ds-button ds-button-primary" :disabled="paper.processing || (internal && (!selected || !paper.coverage_factor))">Enviar para revisão</button>
      </div>
    </template>
  </SlideOver>
</template>

<style scoped>
.paper-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) 40px; gap: 8px; align-items: center; }
.paper-grid[data-set] { grid-template-columns: minmax(0, 1fr) 64px minmax(0, 1.4fr) minmax(0, 1fr) 40px; }
.paper-grid > span { color: var(--pl-muted); font-size: var(--type-caption); }
.paper-wide { grid-column: 1 / -1; }
.paper-row { display: contents; }
.paper-field { display: block; min-width: 0; }
.paper-field > span { display: none; }
@media (max-width: 560px) {
  .paper-grid, .paper-grid[data-set] { grid-template-columns: minmax(0, 1fr); gap: 12px; }
  .paper-grid > span { display: none; }
  .paper-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 12px; border-top: 1px solid var(--pl-line); padding-top: 8px; }
  .paper-field > span { display: block; color: var(--pl-muted); font-size: var(--type-caption); margin-bottom: 4px; }
  .paper-grid:not([data-set]) .paper-field:last-of-type { grid-column: 1 / -1; }
  .paper-grid :deep(input) { min-width: 0; padding-inline: 8px; }
}
</style>
