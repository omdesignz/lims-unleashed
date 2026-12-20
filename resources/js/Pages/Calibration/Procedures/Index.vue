<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  procedures: { type: Array, default: () => [] },
  disciplines: { type: Object, default: () => ({}) },
  models: { type: Object, default: () => ({}) },
  templates: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const canManage = computed(() => hasPermission('manage_calibration_resources'))
const statuses = { active: { label: 'Em vigor', tone: 'ok' }, draft: { label: 'Rascunho', tone: 'wait' }, retired: { label: 'Retirado', tone: 'neutral' } }
const count = status => props.procedures.filter(item => item.status === status).length
const filter = ref('')
const cells = computed(() => [
  { key: '', label: 'Todos', value: props.procedures.length },
  ...Object.entries(statuses).map(([key, { label }]) => ({ key, label: key === 'draft' ? 'Rascunhos' : key === 'retired' ? 'Retirados' : label, value: count(key) })),
])
const rows = computed(() => props.procedures.filter(item => !filter.value || item.status === filter.value))
const choosing = ref(false)
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Procedimentos de calibração" />
    <PageHeader :trail="[{ title: 'Procedimentos' }]" title="Procedimentos" lede="O que se mede em cada tipo de instrumento, com que leituras e com que balanço de incerteza.">
      <template v-if="canManage" #actions><button type="button" class="ds-button ds-button-primary" @click="choosing = true"><Plus aria-hidden="true" /> Novo procedimento</button></template>
    </PageHeader>

    <StateCells v-if="procedures.length" v-model="filter" :items="cells" label="Filtrar procedimentos" />

    <section v-if="procedures.length" class="pl-panel" aria-label="Procedimentos">
      <DataTable v-if="rows.length">
        <thead><tr><th scope="col">Procedimento</th><th scope="col">Grandeza</th><th scope="col">Medição</th><th scope="col">Estado</th><th scope="col" class="text-right">Calibrações</th></tr></thead>
        <tbody>
          <tr v-for="procedure in rows" :key="procedure.id">
            <td><Link :href="route('calibration.procedures.edit', procedure.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ procedure.title }}</Link><span class="block text-xs text-[var(--pl-muted)]">{{ [`${procedure.code}, revisão ${procedure.revision}`, procedure.method_reference].filter(Boolean).join(' · ') }}</span></td>
            <td>{{ disciplines[procedure.discipline] }}<span class="block text-xs text-[var(--pl-muted)]">{{ procedure.accredited ? 'Dentro da acreditação' : 'Fora da acreditação' }}</span></td>
            <td>{{ counted(procedure.points, 'ponto') }}, {{ counted(Number(procedure.repetitions), 'leitura') }}<span class="block text-xs text-[var(--pl-muted)]">{{ counted(procedure.components, 'contribuição', 'contribuições') }} para a incerteza</span></td>
            <td><StatusChip :tone="statuses[procedure.status].tone">{{ statuses[procedure.status].label }}</StatusChip><span class="mt-1 block text-xs text-[var(--pl-muted)]">{{ procedure.status === 'draft' ? (procedure.missing.length ? counted(procedure.missing.length, 'dado em falta', 'dados em falta') : 'Pronto a aprovar') : procedure.approved_at ? `${formatDate(procedure.approved_at)}, ${procedure.approved_by ?? 'sistema'}` : '' }}</span></td>
            <td class="pl-num text-right">{{ procedure.jobs_count }}</td>
          </tr>
        </tbody>
      </DataTable>
      <p v-else class="px-4 py-12 text-center text-sm text-[var(--pl-muted)]">Nenhum procedimento neste estado.</p>
    </section>

    <section v-else class="pl-panel" aria-labelledby="procedure-start">
      <div class="pl-panel-head"><h2 id="procedure-start" class="font-semibold">Comece por um modelo</h2></div>
      <ul class="pl-ruled template-grid">
        <li v-for="template in templates" :key="template.key">
          <component :is="canManage ? Link : 'div'" :href="canManage ? route('calibration.procedures.create', { template: template.key }) : undefined" class="template">
            <strong>{{ template.title }}</strong><span>{{ template.description }}</span><small>{{ template.method_reference || disciplines[template.discipline] }}</small>
          </component>
        </li>
      </ul>
    </section>

    <SlideOver v-if="choosing" title="Novo procedimento" description="Um modelo traz os pontos, as leituras e o balanço de incerteza. Tudo pode ser mudado a seguir." @closed="choosing = false">
      <template #content>
        <ul class="divide-y divide-[var(--pl-line)]">
          <li v-for="template in templates" :key="template.key">
            <Link :href="route('calibration.procedures.create', { template: template.key })" class="template px-6"><strong>{{ template.title }}</strong><span>{{ template.description }}</span><small>{{ template.method_reference || disciplines[template.discipline] }}</small></Link>
          </li>
        </ul>
      </template>
    </SlideOver>
  </div>
</template>

<style scoped>
.template-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr)); }
.template { display: grid; height: 100%; align-content: start; gap: 6px; background: var(--pl-bg); padding: 16px; font-size: var(--type-body); }
a.template:hover { background: var(--pl-layer); }
.template span, .template small { color: var(--pl-muted); }
.template small { font-size: var(--type-caption); }
</style>
