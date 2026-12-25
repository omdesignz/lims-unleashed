<script setup>
import { computed, ref, toRefs, unref } from 'vue'
import { Head, Link, useForm, useRemember } from '@inertiajs/vue3'
import { Plus, Search, ArrowRight } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import { focusCertificate, matchesStandard, priority, queues } from '@/Support/calibrationTrace.mjs'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import StandardFields from '../partials/StandardFields.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  contextLabId: { type: Number, required: true },
  can: { type: Object, required: true },
  item: { type: Object, default: null },
  today: { type: String, required: true },
  standards: { type: Array, default: () => [] },
  disciplines: { type: Object, default: () => ({}) },
  kinds: { type: Object, default: () => ({}) },
})

const filters = useRemember({ filter: 'all', search: '', discipline: '' }, 'Calibration/Standards/' + props.contextLabId)
const { filter, search, discipline } = toRefs(unref(filters))
const available = computed(() => props.standards.filter(item => matchesStandard(item, search.value, discipline.value)))
const labels = { all: 'Todos', review: 'Por rever ou corrigir', investigate: 'Em investigação', due: 'Vencidos ou até 60 dias', blocked: 'Indisponíveis', ready: 'Prontos a usar' }
const cells = computed(() => Object.entries(labels).map(([key, label]) => ({
  key, label, value: available.value.filter(queues[key]).length, tone: key === 'investigate' ? 'bad' : undefined,
})))
const rows = computed(() => available.value.filter(queues[filter.value]).sort((a, b) => priority(a) - priority(b)
  || (a.days_left ?? Infinity) - (b.days_left ?? Infinity) || a.code.localeCompare(b.code, 'pt')))
function state(item) {
  if (item.alerts.length) return { tone: 'bad', label: 'Em investigação' }
  if (item.status === 'retired') return { tone: 'neutral', label: 'Retirado' }
  if (item.returned.length) return { tone: 'bad', label: 'A corrigir' }
  if (item.pending.length) return { tone: 'wait', label: 'Por rever' }
  if (item.problem) return { tone: 'bad', label: item.certificate ? 'Indisponível' : 'Juntar certificado' }
  if (item.days_left === 0) return { tone: 'wait', label: 'Vence hoje' }
  if (item.days_left <= 60) return { tone: 'wait', label: 'Vence em ' + counted(item.days_left, 'dia') }
  return { tone: 'ok', label: 'Pronto a usar' }
}

const creating = ref(Boolean(props.item && props.can.manage))
const form = useForm({
  context_lab_id: props.contextLabId, code: props.item?.code ?? '', name: props.item?.name ?? '', discipline: '', kind: props.item ? 'scale' : 'set', unit: '',
  manufacturer: props.item?.brand ?? '', model: props.item?.model ?? '', serial_number: props.item?.serial_number ?? '',
  inventory_item_id: props.item?.id ?? null, status: 'active', status_reason: '', notes: '',
})
const submit = () => form.post(route('calibration.standards.store'), { preserveScroll: true })
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Padrões e rastreabilidade" />
    <PageHeader :trail="[{ title: 'Padrões' }]" title="Padrões e rastreabilidade" lede="Consulte a validade dos padrões, reveja os certificados e acompanhe os trabalhos afectados.">
      <template #actions>
        <Link v-if="can.materials" :href="route('vap-inventory.reference-materials.index')" class="ds-button ds-button-secondary">Materiais de referência</Link>
        <button v-if="can.manage" type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" /> Novo padrão</button>
      </template>
    </PageHeader>

    <StateCells v-model="filter" :items="cells" label="Filtrar padrões" />

    <section class="pl-panel" aria-label="Registo de padrões">
      <div class="pl-panel-head flex-wrap gap-y-3">
        <h2 class="font-semibold" aria-live="polite">{{ counted(rows.length, 'padrão', 'padrões') }}</h2>
        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row">
          <div class="relative min-w-0 sm:w-80">
            <Search aria-hidden="true" class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 pl-muted" />
            <BaseInput v-model="search" class="ds-field pl-10" type="search" aria-label="Pesquisar padrões" placeholder="Código, série, certificado ou emissor" />
          </div>
          <BaseSelect v-model="discipline" aria-label="Filtrar por grandeza">
            <option value="">Todas as grandezas</option><option v-for="(label, key) in disciplines" :key="key" :value="key">{{ label }}</option>
          </BaseSelect>
        </div>
      </div>
      <div v-if="rows.length" class="standard-row standard-head pl-muted" aria-hidden="true">
        <span>Padrão</span><span>Grandeza e gama</span><span>Certificado actual</span><span>Seguimento</span><span />
      </div>
      <ul class="divide-y divide-[var(--pl-line)]">
        <li v-for="item in rows" :key="item.id">
          <Link :href="route('calibration.standards.show', { standard: item.id, certificate: focusCertificate(item, filter, search) })" class="standard-row focus-visible:outline-offset-[-3px]">
            <span class="grid min-w-0 gap-1"><strong class="font-semibold text-[var(--pl-accent-text)]">{{ item.code }}</strong><span>{{ item.name }}</span><small v-if="item.serial_number" class="pl-muted">N.º {{ item.serial_number }}</small></span>
            <span>{{ disciplines[item.discipline] }}<small class="pl-num mt-1 block pl-muted">{{ item.range ? [...new Set(item.range)].map(n => formatMeasure(n)).join(' a ') : '' }} {{ item.unit }}</small></span>
            <span v-if="item.certificate"><span class="font-medium">{{ item.certificate.number }}</span><small class="mt-1 block pl-muted">{{ item.certificate.issuer }}</small>
              <small class="pl-num mt-1 block" :class="item.days_left < 0 ? 'text-[var(--pl-bad)]' : 'pl-muted'">Até {{ formatDate(item.certificate.due_at) }}</small>
            </span>
            <span v-else class="pl-muted">—</span>
            <span class="grid min-w-0 justify-items-start gap-1">
              <StatusChip :tone="state(item).tone">{{ state(item).label }}</StatusChip>
              <small v-if="item.alerts.length && item.investigation_due" :class="item.investigation_due < today ? 'text-[var(--pl-bad)]' : 'pl-muted'">Prazo de análise · {{ formatDate(item.investigation_due) }}</small>
              <small v-else-if="item.problem && item.certificate && !item.pending.length && !item.returned.length && item.status !== 'retired'" class="pl-muted">{{ item.problem }}</small>
              <small v-else-if="item.certificate?.decision === 'legacy'" class="pl-muted">Registo anterior</small>
            </span>
            <ArrowRight class="hidden size-4 pl-muted md:block" aria-hidden="true" />
          </Link>
        </li>
      </ul>
      <div v-if="!rows.length" class="grid justify-items-center gap-2 px-4 py-12 text-center text-sm">
        <strong>{{ standards.length ? 'Nenhum padrão corresponde aos filtros.' : 'Registe o primeiro padrão de referência.' }}</strong>
        <button v-if="standards.length" type="button" class="ds-link" @click="filter = 'all'; search = ''; discipline = ''">Limpar filtros</button>
        <p v-else class="pl-muted">Depois de o identificar, junte o certificado e os valores para revisão técnica.</p>
      </div>
    </section>

    <SlideOver v-if="creating" title="Novo padrão" description="Os valores e as incertezas juntam-se a seguir, com o certificado." :disabled="form.processing" @closed="creating = false">
      <template #content><form id="standard-create" class="px-6 py-5" @submit.prevent="submit"><StandardFields :form="form" :disciplines="disciplines" :can-equipment="can.equipment" :initial-item="item" :item-name="item ? [item.code, item.name].filter(Boolean).join(' · ') : ''" /></form></template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="creating = false">Voltar</button>
          <button type="submit" form="standard-create" class="ds-button ds-button-primary" :disabled="form.processing">Registar</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>

<style scoped>
.standard-row { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) minmax(0, 1.35fr) minmax(0, 1.1fr) 16px; gap: 8px 20px; align-items: center; padding: 16px 20px; overflow-wrap: anywhere; font-size: var(--type-body, 14px); }
a.standard-row:hover { background: var(--pl-layer); }
.standard-head { border-bottom: 1px solid var(--pl-line); padding-block: 10px; font-size: var(--type-caption); }
.standard-row small { font-size: var(--type-caption); }
@media (max-width: 767px) {
  .standard-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px 16px; padding: 16px; }
  .standard-head { display: none; }
}
</style>
