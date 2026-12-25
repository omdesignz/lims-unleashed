<script setup>
import { computed, ref } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import { ArrowLeft, ArrowUpRight, CircleCheck, Printer } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import SampleList from '@/Components/customer-requests/SampleList.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'
import { qrCodeSvg } from '@/Support/label-codes.mjs'
import { printSelection } from '@/Support/sampleLabels.mjs'

defineOptions({ layout: PortalLayout })

const props = defineProps({
  requestId: { type: Number, required: true },
  sheet: Object,
  blocker: String,
  formats: { type: Object, required: true },
  perSheet: { type: Number, required: true },
})
const page = usePage()
const positions = computed(() => props.sheet?.rows.map(row => row.position) ?? [])
const selected = ref([...positions.value])
const listHeading = ref(null)
const printHeading = ref(null)
const format = ref('A4')
const start = ref(1)
const selection = computed(() => printSelection(props.sheet, selected.value, format.value, start.value, props.perSheet))
const preview = computed(() => selection.value?.preview)
const qr = computed(() => preview.value && 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(qrCodeSvg(preview.value.code, { background: '#ffffff' })))
const conversation = computed(() => route('portal.requests.conversation', props.requestId))

function goTo(heading) {
  heading.focus({ preventScroll: true })
  heading.scrollIntoView({ block: 'start' })
}
</script>

<template>
  <div class="space-y-5 wrap-anywhere">
    <Head title="Etiquetas de amostras" />
    <Link :href="conversation" class="ds-link inline-flex min-h-11 items-center gap-2 text-sm"><ArrowLeft class="size-4" aria-hidden="true" />Voltar ao pedido</Link>
    <PageHeader title="Etiquetas de amostras" :lede="sheet ? sheet.reference + ' · ' + sheet.lab : ''" />
    <p v-if="blocker" class="ds-panel p-5 text-sm" role="status">{{ blocker }}</p>
    <div v-else-if="sheet" class="grid min-w-0 items-start gap-6 xl:grid-cols-[minmax(0,1fr)_23rem]">
      <section class="ds-panel order-2 min-w-0 p-4 sm:p-6 xl:order-1" aria-labelledby="sample-list">
        <h2 id="sample-list" ref="listHeading" tabindex="-1" class="pl-d3 scroll-mt-24">{{ sheet.product }}</h2>
        <p class="ds-copy mt-2 text-sm">Escolha as amostras desta entrega. As já recebidas pelo laboratório ficam de fora.</p>
        <SampleList :samples="sheet.rows">
          <template #selection="{ matches, filtered }">
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-y border-[var(--pl-line)] py-2">
              <span role="status">Seleccionadas · {{ selected.length }} de {{ positions.length }}</span>
              <div class="flex flex-wrap gap-x-3">
                <button v-if="filtered && matches.length" type="button" class="ds-link min-h-10"
                  @click="selected = matches.map(({ sample }) => sample.position)">Só os resultados ({{ matches.length }})</button>
                <button v-if="selected.length !== positions.length" type="button" class="ds-link min-h-10"
                  @click="selected = [...positions]">Seleccionar todas</button>
                <button v-if="selected.length" type="button" class="ds-link min-h-10" @click="selected = []">Limpar selecção</button>
              </div>
            </div>
          </template>
          <template #default="{ sample }">
            <label class="flex cursor-pointer items-start gap-3 py-4">
              <CheckboxInput v-model="selected" :value="sample.position" class="ds-checkbox mt-1 shrink-0" />
              <span class="min-w-0">
                <strong>{{ sample.position }}. {{ sample.name }}</strong>
                <span class="pl-muted mt-1 block">{{ [sample.lot && 'Lote ' + sample.lot, sample.quantity].filter(Boolean).join(' · ') }}</span>
              </span>
            </label>
          </template>
        </SampleList>
        <button type="button" class="ds-link mt-2 min-h-11 text-sm xl:hidden" @click="goTo(printHeading)">Voltar à impressão</button>
      </section>
      <section class="ds-panel order-1 min-w-0 space-y-4 p-4 sm:p-6 xl:sticky xl:top-20 xl:order-2" aria-labelledby="print-options">
        <div class="flex flex-wrap items-center justify-between gap-x-3">
          <h2 id="print-options" ref="printHeading" tabindex="-1" class="pl-d3 scroll-mt-24">Preparar impressão</h2>
          <button type="button" class="ds-link min-h-10 text-sm xl:hidden" @click="goTo(listHeading)">
            Escolher amostras ({{ selected.length }} de {{ positions.length }})
          </button>
        </div>
        <div v-if="preview" class="border border-[var(--pl-line)] bg-white px-3 py-2 text-black" data-label-preview>
          <div class="flex items-center justify-between gap-2 border-b border-black/30 pb-1 text-xs font-bold">
            <span>{{ sheet.reference }}</span><span>{{ preview.position }} / {{ sheet.total }}</span>
          </div>
          <div class="flex items-center gap-2 py-2">
            <img class="size-24 shrink-0" :src="qr" alt="Código QR da amostra" />
            <div class="min-w-0 space-y-1 text-xs">
              <p class="line-clamp-2 text-sm font-bold">{{ preview.name }}</p>
              <p class="truncate font-semibold">Lote {{ preview.lot || '—' }}</p>
              <p v-if="preview.quantity" class="truncate">{{ preview.quantity }}</p>
              <p class="truncate">{{ sheet.lab }}</p>
            </div>
          </div>
          <p class="border-t border-black/30 pt-1 font-mono text-xs">{{ preview.code }}</p>
        </div>
        <div class="ds-field-group">
          <label for="label-format" class="ds-field-label">Papel</label>
          <BaseSelect id="label-format" v-model="format" class="ds-field">
            <option v-for="(stock, key) in formats" :key="key" :value="key">{{ stock.name }} · {{ stock.width }} × {{ stock.height }} mm</option>
          </BaseSelect>
        </div>
        <div v-if="format === 'A4'" class="ds-field-group">
          <label for="label-start" class="ds-field-label">Primeira posição livre</label>
          <BaseInput id="label-start" v-model.number="start" type="number" min="1" :max="perSheet" step="1" class="ds-field" />
          <p class="ds-field-hint">{{ perSheet }} etiquetas por folha. Conte da esquerda para a direita.</p>
        </div>
        <p v-if="page.props.errors?.labels" role="alert" class="ds-field-error">{{ page.props.errors.labels }}</p>
        <template v-if="selection">
          <p class="flex items-center gap-2 text-sm font-semibold" aria-live="polite">
            <CircleCheck class="size-4 text-[var(--pl-ok)]" aria-hidden="true" />
            {{ selected.length }} {{ selected.length === 1 ? 'etiqueta' : 'etiquetas' }} · {{ selection.pages }} {{ selection.pages === 1 ? 'página' : 'páginas' }}
          </p>
          <a class="ds-button ds-button-primary w-full" :href="route('portal.requests.labels.pdf', { id: requestId, ...selection.query })" target="_blank" rel="noopener">
            <Printer aria-hidden="true" />Abrir PDF para imprimir<ArrowUpRight aria-hidden="true" />
          </a>
        </template>
        <p v-else role="status" class="ds-field-error">{{ selected.length ? 'Indique uma posição entre 1 e ' + perSheet + '.' : 'Seleccione pelo menos uma amostra.' }}</p>
        <p class="ds-copy text-sm">Imprima a 100% e cole cada etiqueta na amostra correspondente. A reimpressão mantém o mesmo código.</p>
      </section>
    </div>
  </div>
</template>
