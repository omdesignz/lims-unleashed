<script setup>
import { computed, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { ArrowRight, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import ScheduleForm from './partials/ScheduleForm.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import { usePermission } from '@/Composables/usePermissions'
import { grouped } from '@/Support/reports.mjs'
import { formatDate, timeFromNow } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  labId: { type: Number, required: true },
  reports: { type: Array, required: true },
  schedules: { type: Array, required: true },
  customers: { type: Array, default: () => [] },
  people: { type: Array, required: true },
  frequencies: { type: Array, required: true },
})
const { hasPermission } = usePermission()
const userId = computed(() => usePage().props.auth.user.id)
const groups = computed(() => grouped(props.reports))
const editing = ref(null)
const { decision, confirm } = useConfirmation()
const quick = [['last_month', 'Mês passado'], ['last_quarter', 'Trimestre passado'], ['this_year', 'Este ano']]
const elsewhere = computed(() => [
  ['Os meus gráficos', 'Escolha os dados e a forma, e guarde-os no seu quadro.', route('analytics.board')],
  hasPermission('view_samples') && ['Amostras em detalhe', 'Filtre por estado, departamento ou descarte.', route('vap_samples.reports')],
  hasPermission('view_inventory') && ['Análise do inventário', 'Valor, rotação e movimentos.', route('vap-inventory.analytics.index')],
].filter(Boolean))

async function stop(schedule) {
  const alone = schedule.mine || schedule.recipients.length === 1
  const sure = await confirm(alone
    ? { title: 'Terminar este envio?', description: `${schedule.title} deixa de chegar a todos os que o recebem.`, confirm: 'Terminar', variant: 'warning' }
    : { title: 'Deixar de receber?', description: `${schedule.title} continua a chegar às outras pessoas.`, confirm: 'Deixar de receber', variant: 'warning' })
  if (sure) router.delete(route('laboratory-reports.schedules.destroy', schedule.id), { preserveScroll: true })
}
</script>

<template>
  <div class="pl-page space-y-8" data-template="queue">
    <PageHeader title="Relatórios" :trail="[{ title: 'Relatórios' }]" lede="Cada relatório responde a uma pergunta com o que já está registado no laboratório.">
      <template v-if="reports.length" #actions><button type="button" class="ds-button ds-button-secondary" @click="editing = {}"><Plus aria-hidden="true" class="size-4" /> Receber por e-mail</button></template>
    </PageHeader>

    <div v-if="!reports.length" class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Ainda não tem relatórios.</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">Aparecem aqui os que correspondem às suas permissões. Fale com quem gere as contas.</p></div>
    <div v-else class="lr">
      <div class="min-w-0">
        <section v-for="group in groups" :key="group.name" class="lr-group" :aria-label="group.name">
          <h2>{{ group.name }}</h2>
          <ul>
            <li v-for="report in group.reports" :key="report.key">
              <div class="min-w-0"><Link :href="route('laboratory-reports.show', report.key)" class="lr-title">{{ report.title }}</Link><p>{{ report.question }}</p></div>
              <nav v-if="!report.needs_customer" :aria-label="`${report.title}: períodos`"><Link v-for="[period, label] in quick" :key="period" :href="route('laboratory-reports.show', { report: report.key, period })" class="ds-link">{{ label }}</Link></nav>
              <nav v-else :aria-label="report.title"><Link :href="route('laboratory-reports.show', report.key)" class="ds-link">Escolher cliente</Link></nav>
            </li>
          </ul>
        </section>
      </div>

      <aside class="grid min-w-0 content-start gap-8">
        <section aria-labelledby="mail-title">
          <h2 id="mail-title" class="lr-head">Por e-mail</h2>
          <ul v-if="schedules.length">
            <li v-for="schedule in schedules" :key="schedule.id" class="lr-mail">
              <p class="font-semibold">{{ [schedule.title, schedule.customer?.name].filter(Boolean).join(', ') }}</p>
              <p>{{ schedule.when }}. Próximo a {{ formatDate(schedule.next_run_on) }}.</p>
              <p class="text-[var(--pl-muted)]">{{ schedule.recipients.map(person => person.name).join(', ') }}<template v-if="schedule.last_sent_at">. Enviado {{ timeFromNow(schedule.last_sent_at) }}</template></p>
              <p v-if="schedule.problem" class="text-[var(--pl-bad)]">{{ schedule.problem }}</p>
              <div class="flex gap-4"><button v-if="schedule.mine" type="button" class="ds-link" :aria-label="`Alterar o envio de ${schedule.title}`" @click="editing = schedule">Alterar</button><button type="button" class="ds-link" :aria-label="`${schedule.mine ? 'Terminar' : 'Deixar de receber'}: ${schedule.title}`" @click="stop(schedule)">{{ schedule.mine ? 'Terminar' : 'Deixar de receber' }}</button></div>
            </li>
          </ul>
          <p v-else class="py-4 text-sm text-[var(--pl-muted)]">Receba um relatório em PDF no início de cada semana, mês ou trimestre.</p>
        </section>
        <section aria-labelledby="else-title">
          <h2 id="else-title" class="lr-head">Para explorar</h2>
          <Link v-for="[title, text, url] in elsewhere" :key="url" :href="url" class="lr-else"><span><strong>{{ title }}</strong><small>{{ text }}</small></span><ArrowRight aria-hidden="true" class="size-4 shrink-0" /></Link>
        </section>
      </aside>
    </div>

    <ScheduleForm v-if="editing" :key="editing.id ?? 'new'" :lab-id="labId" :reports="reports" :customers="customers" :people="people" :frequencies="frequencies" :schedule="editing" :user-id="userId" @closed="editing = null" />
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>

<style scoped>
.lr { display: grid; grid-template-columns: minmax(0, 8fr) minmax(280px, 4fr); align-items: start; gap: 48px; }
.lr-group { display: grid; grid-template-columns: 128px minmax(0, 1fr); gap: 0 24px; border-top: 1px solid var(--pl-line-strong); }
.lr-group > h2 { padding: 20px 0; font-size: var(--type-body); font-weight: 600; }
.lr-group li { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: end; gap: 8px 24px; border-bottom: 1px solid var(--pl-line); padding: 18px 0; }
.lr-group li:last-child { border-bottom: 0; }
.lr-group li p { max-width: 54ch; color: var(--pl-muted); font-size: var(--type-body); }
.lr-group nav { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: var(--type-body); }
.lr-title { font-size: var(--type-lead); font-weight: 600; }
.lr-title:hover { color: var(--pl-accent-text); }
.lr-head { border-bottom: 1px solid var(--pl-line-strong); padding-bottom: 10px; font-size: var(--type-lead); font-weight: 600; }
.lr-mail { display: grid; gap: 4px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; font-size: var(--type-body); overflow-wrap: anywhere; }
.lr-else { display: flex; align-items: center; justify-content: space-between; gap: 16px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; font-size: var(--type-body); }
.lr-else:hover { color: var(--pl-accent-text); }
.lr-else strong { display: block; font-weight: 500; }
.lr-else small { color: var(--pl-muted); font-size: var(--type-caption); }
@media (max-width: 1099px) { .lr { grid-template-columns: minmax(0, 1fr); gap: 40px; } }
@media (max-width: 767px) {
  .lr-group { grid-template-columns: minmax(0, 1fr); }
  .lr-group > h2 { padding: 12px 0 0; color: var(--pl-muted); font-weight: 500; }
  .lr-group li { grid-template-columns: minmax(0, 1fr); }
  .lr-group nav a, .lr-mail button { min-height: 44px; display: inline-flex; align-items: center; }
}
</style>
