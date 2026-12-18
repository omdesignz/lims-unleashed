<script setup>
import { computed, inject, ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ArrowRight, CalendarDays, CircleCheck, CirclePause, Clock, FlaskConical, Package, Search, X } from '@lucide/vue'
import { planoShellKey } from '@/Support/planoShell'
import { sampleDate, sampleGroupLabels, sampleStatusLabels, sampleStatusTones } from '@/Utils/samplePresentation'
import { usePermission } from '@/Composables/usePermissions'
import { useDashboardLayout } from '@/Composables/useDashboardLayout'
import DashboardGrid from '@/Components/plano/DashboardGrid.vue'
import LaboratoryIllustration from '@/Components/plano/LaboratoryIllustration.vue'
import PendingLaboratory from '@/Components/PendingLaboratory.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import Pagination from '@/Components/pagination.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'

defineOptions({ layout: Layout })
const props = defineProps({ guide: Object, lab: Object, filters: Object, metrics: Object, samples: Object, stockAlerts: Number })
const form = useForm({ search: props.filters.search ?? '', status: props.filters.status ?? '' })
const reminder = useForm({ operation: 'pause' })
const { hasPermission } = usePermission()
const shell = inject(planoShellKey)
const shortcuts = computed(() => shell.areas.value.filter(area => area.key !== 'home'))
const flow = computed(() => [
  { key: 'POR_INICIAR', label: sampleGroupLabels.POR_INICIAR, value: props.metrics.waiting, icon: Clock },
  { key: 'EN_PROGRESO', label: sampleGroupLabels.EN_PROGRESO, value: props.metrics.in_progress, icon: FlaskConical },
  { key: 'EN_PAUSA', label: sampleGroupLabels.EN_PAUSA, value: props.metrics.on_hold, icon: CirclePause },
  { key: 'COMPLETADO', label: sampleGroupLabels.COMPLETADO, value: props.metrics.completed, icon: CircleCheck },
])
// The person orders the blocks of their own Hoje page; the order follows their account.
const todayBlocks = computed(() => [
  { key: 'flow', label: 'Estado das amostras' },
  { key: 'queue', label: 'Na sua bancada' },
  ...(hasPermission('view_inventory') ? [{ key: 'stock', label: 'Reposição de existências' }] : []),
])
const arranging = ref(false)
const {
  order: todayOrder,
  isCustomised: todayCustomised,
  saveError: todayLayoutError,
  save: saveTodayLayout,
  reset: resetTodayLayout,
} = useDashboardLayout('today', () => todayBlocks.value.map((block) => block.key))
const statusOptions = [{ value: '', label: 'Todos os estados' }, ...Object.entries(sampleStatusLabels).map(([value, label]) => ({ value, label }))]
const today = new Intl.DateTimeFormat('pt-AO', {
  weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Africa/Luanda',
}).format(new Date())

watch(() => props.filters, ({ search, status }) => {
  form.search = search ?? ''
  form.status = status ?? ''
})

function filter(status = form.status) {
  form.status = status
  form.get(route('dashboard'), { preserveState: true, preserveScroll: true, replace: true })
}

function clearFilters() {
  form.search = ''
  filter('')
}
</script>

<template>
  <div class="pl-page pl-today" data-template="today">
    <Head title="Hoje" />
    <header class="pl-today-head">
      <div>
        <p class="pl-today-date"><CalendarDays aria-hidden="true" />{{ today }}</p>
        <h1 id="today-title" class="pl-d1">Hoje</h1>
      </div>
      <div v-if="lab" class="pl-today-site">
        <strong>{{ lab.name }}</strong>
        <span v-if="lab.network_name">{{ lab.network_name }}</span>
      </div>
    </header>
    <PendingLaboratory v-if="!lab" />
    <template v-else>
      <aside v-if="guide && guide.read < guide.total && !$page.props.fromGuide && !guide.dismissed" class="guide-invite">
        <Link :href="route('users.guide')">
          <LaboratoryIllustration class="guide-illustration" />
          <span class="guide-copy">
            <strong>{{ guide.revision ? 'Continuar guia' : 'Primeiros passos' }}</strong>
            <span v-if="guide.revision">{{ guide.read }} de {{ guide.total }} lidos</span>
            <span v-else class="guide-intro">Confirme o laboratório e prepare a sua conta.</span>
          </span>
          <span class="guide-link"><span>Abrir guia</span><ArrowRight aria-hidden="true" /></span>
        </Link>
        <button type="button" class="ds-icon-button" :disabled="reminder.processing" aria-label="Ocultar guia na página Hoje"
          @click="reminder.transform(data => ({ ...data, lab_id: lab.id, revision: guide.revision })).patch(route('users.guide.update'), { preserveScroll: true })">
          <X aria-hidden="true" />
        </button>
      </aside>
      <p v-if="reminder.hasErrors" role="alert" class="ds-field-error">{{ Object.values(reminder.errors)[0] }}</p>
      <DashboardGrid
        v-if="metrics"
        v-model:editing="arranging"
        :blocks="todayBlocks"
        :order="todayOrder"
        :customised="todayCustomised"
        :error="todayLayoutError"
        label="a página Hoje"
        @reorder="saveTodayLayout"
        @reset="resetTodayLayout"
      >
        <template #flow>
          <StateCells
            :items="flow"
            :model-value="form.status"
            label="Filtrar as amostras da bancada"
            @update:model-value="filter(form.status === $event ? '' : $event)"
          />
          <Link v-if="metrics.overdue" :href="route('vap_samples.queue', { due: 'overdue' })" class="pl-banner pl-banner-bad mt-4 justify-between">
            <span>{{ metrics.overdue === 1 ? '1 amostra com prazo ultrapassado' : `${metrics.overdue} amostras com prazo ultrapassado` }}</span>
            <span class="font-semibold">Ver atrasadas →</span>
          </Link>
        </template>
        <template #queue>
          <section aria-labelledby="queue-heading" :aria-busy="form.processing">
            <div class="pl-bench-title">
              <h2 id="queue-heading" class="pl-d3">Na sua bancada</h2>
              <Link :href="route('vap_samples.queue')" class="pl-acc">Fila completa <ArrowRight aria-hidden="true" /></Link>
            </div>
            <form class="pl-filter" role="search" @submit.prevent="filter()">
              <div class="pl-bench-search">
                <label for="today-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Código ou nome da amostra</span></label>
                <BaseInput id="today-search" v-model="form.search" type="search" data-bare class="pl-filter-input" placeholder="Código ou nome da amostra" maxlength="100" />
                <button v-if="form.search || form.status" type="button" class="ds-icon-button" aria-label="Limpar filtros" @click="clearFilters"><X aria-hidden="true" /></button>
              </div>
              <div class="min-w-0 flex-1 sm:w-48 sm:flex-none"><BaseSelect :model-value="form.status" :options="statusOptions" aria-label="Estado da amostra" @update:model-value="filter($event)" /></div>
              <button class="ds-button ds-button-secondary" type="submit" :disabled="form.processing">{{ form.processing ? 'A procurar…' : 'Procurar' }}</button>
            </form>
            <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors)[0] }}</p>
            <div class="pl-panel">
              <DataTable v-if="samples.data.length" aria-labelledby="queue-heading">
                <thead><tr><th scope="col">Código</th><th scope="col">Amostra</th><th scope="col">Estado</th><th scope="col" class="text-right">Entrega</th></tr></thead>
                <tbody>
                  <tr v-for="sample in samples.data" :key="sample.id">
                    <td><Link :href="route('vap_samples.show', sample.id)" class="pl-num pl-specimen-link">{{ sample.code || 'Por atribuir' }}</Link></td>
                    <td class="pl-specimen-name">{{ sample.name }}</td>
                    <td><StatusChip :tone="sampleStatusTones[sample.status]">{{ sampleStatusLabels[sample.status] || sample.status }}</StatusChip></td>
                    <td class="text-right">
                      <span class="pl-num" :class="{ 'font-semibold text-[var(--pl-bad)]': sample.overdue }">{{ sample.report_due_on ? sampleDate(sample.report_due_on) : 'Sem data' }}</span>
                      <StatusChip v-if="sample.overdue" tone="bad" class="ml-2">Atrasada</StatusChip>
                      <StatusChip v-else-if="sample.urgent" tone="wait" class="ml-2">Urgente</StatusChip>
                    </td>
                  </tr>
                </tbody>
              </DataTable>
              <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
                <span class="pl-k">{{ form.search || form.status ? 'Nenhuma amostra neste filtro' : 'Ainda não há amostras' }}</span>
                <p class="text-sm text-[var(--pl-muted)]">{{ form.search || form.status ? 'Experimente outro código, nome ou estado.' : 'As amostras recebidas neste laboratório aparecerão aqui.' }}</p>
              </div>
              <Pagination v-if="samples.total" v-bind="samples" />
            </div>
          </section>
        </template>
        <template #stock>
          <div class="pl-bench-stock">
            <Package aria-hidden="true" />
            <span :class="{ 'font-semibold text-[var(--pl-bad)]': stockAlerts }">
              {{ !stockAlerts ? 'Sem alertas de reposição' : stockAlerts === 1 ? '1 posição a repor' : `${stockAlerts} posições a repor` }}
            </span>
            <Link v-if="lab.network_id" :href="route('lab-network.index', lab.network_id)" class="pl-acc">Encontrar materiais na rede <ArrowRight aria-hidden="true" /></Link>
          </div>
        </template>
      </DashboardGrid>
      <section v-else aria-labelledby="area-heading" class="mt-6">
        <h2 id="area-heading" class="pl-d3">As suas áreas de trabalho</h2>
        <p v-if="shortcuts.length" class="mt-2 text-sm text-[var(--pl-muted)]">
          Abra uma área para começar. Se faltar uma função, peça ao responsável do laboratório que reveja o seu acesso.
        </p>
        <div v-else class="mt-4 max-w-[64ch] space-y-4 border-s-4 border-[var(--pl-accent)] bg-[var(--pl-layer)] p-4">
          <p>A sua conta ainda não tem acesso às áreas operacionais deste laboratório. Confirme o laboratório activo e peça ao responsável que reveja as suas permissões.</p>
          <div class="flex flex-wrap gap-3">
            <Link :href="route('users.profile')" class="ds-button ds-button-primary">Rever a minha conta</Link>
            <Link :href="route('users.help')" class="ds-button ds-button-secondary">Manual operacional</Link>
          </div>
        </div>
        <ul v-if="shortcuts.length" class="mt-4 grid gap-3 md:grid-cols-2">
          <li v-for="area in shortcuts" :key="area.key">
            <Link :href="area.href" class="flex h-full items-center justify-between gap-4 border border-[var(--pl-line)] p-4 hover:bg-[var(--pl-layer)]">
              <span class="grid gap-1">
                <strong>{{ area.label }}</strong>
                <span class="text-sm text-[var(--pl-muted)]">{{ area.sections[0].items[0].label }}</span>
              </span>
              <ArrowRight class="size-5 text-[var(--pl-accent-text)]" aria-hidden="true" />
            </Link>
          </li>
        </ul>
        <Link :href="route('notifications.index')" class="pl-acc mt-4">Ver notificações <ArrowRight aria-hidden="true" /></Link>
      </section>

      <div v-if="!metrics && hasPermission('view_inventory')" class="pl-bench-stock">
        <Package aria-hidden="true" />
        <span :class="{ 'font-semibold text-[var(--pl-bad)]': stockAlerts }">
          {{ !stockAlerts ? 'Sem alertas de reposição' : stockAlerts === 1 ? '1 posição a repor' : `${stockAlerts} posições a repor` }}
        </span>
        <Link v-if="lab.network_id" :href="route('lab-network.index', lab.network_id)" class="pl-acc">Encontrar materiais na rede <ArrowRight aria-hidden="true" /></Link>
      </div>
    </template>
  </div>
</template>

<style scoped>
.guide-invite, .guide-invite a, .guide-link { display: flex; align-items: center; gap: 16px; }
.guide-invite {
  margin-bottom: 16px;
  padding-inline: 16px 8px;
  background: var(--ink);
  color: var(--paper);
  box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--paper) 20%, transparent);
}
.guide-invite a { flex: 1; padding-block: 8px; color: inherit; font-size: var(--type-body); }
.guide-invite a:hover .guide-link { text-decoration: underline; text-underline-offset: 4px; }
.guide-invite button { flex: none; color: inherit; }
.guide-invite button:hover { background: color-mix(in srgb, var(--paper) 12%, transparent); }
.guide-invite :focus-visible { outline: 2px solid var(--paper); outline-offset: -4px; }
.guide-illustration { flex: none; width: 112px; height: auto; }
.guide-copy { display: grid; gap: 4px; }
.guide-copy strong { font-size: var(--type-lead); }
.guide-copy > span { color: color-mix(in srgb, var(--paper) 84%, var(--ink)); }
.guide-link { margin-left: auto; gap: 8px; font-weight: 600; white-space: nowrap; }
.guide-link svg, .guide-invite button svg { width: 16px; height: 16px; }
@media (max-width: 960px) {
  .guide-invite { padding-inline: 8px 4px; }
  .guide-invite, .guide-invite a { gap: 8px; }
  .guide-invite a { min-height: 64px; }
  .guide-illustration { width: 80px; stroke-width: 1.5; }
  .guide-link > span, .guide-intro { display: none; }
  .guide-copy { gap: 0; }
  .guide-copy > span { font-size: var(--type-caption); }
}
@media (max-width: 600px) {
  .pl-today-head > div:first-child { display: flex; flex-wrap: wrap-reverse; align-items: baseline; gap: 4px 12px; }
  .pl-today-date { order: 1; margin: 0; font-size: var(--type-caption); }
  .pl-today-date svg { display: none; }
}
@media (max-width: 359px) {
  .guide-illustration { width: 48px; }
}
</style>
