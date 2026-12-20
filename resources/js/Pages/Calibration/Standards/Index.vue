<script setup>
import { computed, ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import StandardFields from '../partials/StandardFields.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  standards: { type: Array, default: () => [] },
  disciplines: { type: Object, default: () => ({}) },
  kinds: { type: Object, default: () => ({}) },
})

const { hasPermission } = usePermission()
const groups = { '': () => true, ready: item => !item.problem, soon: item => !item.problem && item.days_left <= 60, blocked: item => item.problem && item.status !== 'retired' }
const filter = ref('')
const count = key => props.standards.filter(groups[key]).length
const cells = computed(() => [
  { key: '', label: 'Todos', value: props.standards.length },
  { key: 'ready', label: 'Prontos a usar', value: count('ready') },
  { key: 'soon', label: 'Vencem em 60 dias', value: count('soon') },
  { key: 'blocked', label: 'Sem poder ser usados', value: count('blocked'), tone: count('blocked') ? 'bad' : undefined },
])
const byDiscipline = computed(() => Object.entries(props.disciplines)
  .map(([key, label]) => ({ key, label, items: props.standards.filter(item => item.discipline === key && groups[filter.value](item)) })).filter(group => group.items.length))
const state = item => item.problem ? { tone: item.status === 'retired' ? 'neutral' : 'bad', label: item.problem } : { tone: item.days_left <= 60 ? 'wait' : 'ok', label: item.days_left <= 60 ? `Vence em ${counted(item.days_left, 'dia')}` : 'Pronto' }

const creating = ref(false)
const form = useForm({ code: '', name: '', discipline: 'mass', kind: 'set', unit: '', manufacturer: '', model: '', serial_number: '', inventory_item_id: null, status: 'active', status_reason: '', notes: '' })
const submit = () => form.post(route('calibration.standards.store'), { preserveScroll: true })
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Padrões" />
    <PageHeader :trail="[{ title: 'Padrões' }]" title="Padrões" lede="O que liga os resultados do laboratório às unidades: cada padrão com o certificado que o sustenta.">
      <template v-if="hasPermission('manage_calibration_resources')" #actions><button type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" /> Novo padrão</button></template>
    </PageHeader>

    <StateCells v-model="filter" :items="cells" label="Filtrar padrões" />

    <section v-for="group in byDiscipline" :key="group.key" class="pl-panel" :aria-label="group.label">
      <div class="pl-panel-head"><h2 class="font-semibold">{{ group.label }}</h2><span class="pl-num text-sm text-[var(--pl-muted)]">{{ group.items.length }}</span></div>
      <ul class="divide-y divide-[var(--pl-line)]">
        <li v-for="standard in group.items" :key="standard.id">
          <Link :href="route('calibration.standards.show', standard.id)" class="standard-row">
            <span class="min-w-0"><strong class="font-semibold">{{ standard.name }}</strong><span class="block text-xs text-[var(--pl-muted)]">{{ [standard.code, standard.serial_number && `N.º ${standard.serial_number}`].filter(Boolean).join(' · ') }}</span></span>
            <span class="pl-num text-sm">{{ standard.range ? `${formatMeasure(standard.range[0])} a ${formatMeasure(standard.range[1])} ${standard.unit}` : standard.unit }}</span>
            <span class="min-w-0 text-sm">{{ standard.certificate ? standard.certificate.number : 'Sem certificado' }}<span v-if="standard.certificate" class="block text-xs text-[var(--pl-muted)]">{{ standard.certificate.issuer }}, até {{ formatDate(standard.certificate.due_at) }}</span></span>
            <span class="standard-state"><StatusChip :tone="state(standard).tone">{{ state(standard).label }}</StatusChip></span>
          </Link>
        </li>
      </ul>
    </section>
    <p v-if="!byDiscipline.length" class="pl-panel px-4 py-12 text-center text-sm text-[var(--pl-muted)]">{{ standards.length ? 'Nenhum padrão neste estado.' : 'Ainda não há padrões. Registe o primeiro com os valores do certificado.' }}</p>

    <SlideOver v-if="creating" title="Novo padrão" description="Os valores e as incertezas juntam-se a seguir, com o certificado." :disabled="form.processing" @closed="creating = false">
      <template #content><form id="standard-create" class="px-6 py-5" @submit.prevent="submit"><StandardFields :form="form" :disciplines="disciplines" /></form></template>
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
.standard-row { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 1.2fr); gap: 8px 24px; align-items: center; padding: 14px 16px; }
.standard-row:hover { background: var(--pl-layer); }
.standard-state { text-align: right; }
@media (max-width: 767px) { .standard-row { grid-template-columns: minmax(0, 1fr); } .standard-state { text-align: left; } }
</style>
