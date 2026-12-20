<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import AccessForm from './partials/AccessForm.vue'
import ConnectionGuide from './partials/ConnectionGuide.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import { asked, outcomeTones, states } from '@/Support/agents.mjs'
import { counted, formatDate, timeFromNow } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  address: { type: String, required: true },
  available: Boolean,
  labId: { type: Number, required: true },
  can: { type: Object, required: true },
  validity: { type: Array, required: true },
  accesses: { type: Array, required: true },
  month: { type: Object, required: true },
  filters: { type: Object, required: true },
  activity: { type: Array, required: true },
  tools: { type: Array, required: true },
  registers: { type: Array, default: () => [] },
})
const creating = ref(false)
const ending = ref(null)
const { decision, confirm } = useConfirmation()
const shown = [[null, 'Tudo'], ['writes', 'Registos'], ['refused', 'Recusados']]
const reads = computed(() => props.tools.filter(tool => !tool.writes))
const writes = computed(() => props.tools.filter(tool => tool.writes))
const titles = computed(() => Object.fromEntries(props.tools.map(tool => [tool.name, tool.title])))
const ordered = computed(() => [...props.accesses].sort((a, b) => (b.state === 'active') - (a.state === 'active')))
const never = ['Aprovar, validar ou assinar', 'Emitir certificados ou facturas', 'Enviar documentos a clientes', 'Alterar ou eliminar o que já foi registado', 'Ver o que a sua conta não vê']

function filter(show) {
  router.get(route('agents.index'), show ? { show } : {}, { only: ['activity', 'filters'], preserveState: true, preserveScroll: true, replace: true })
}
async function end(access) {
  const sure = await confirm({ title: `Terminar «${access.name}»?`, description: 'O agente deixa de entrar de imediato. O que já registou fica.', confirm: 'Terminar acesso', variant: 'warning' })
  if (!sure) return
  router.delete(route('agents.destroy', access.id), { preserveScroll: true, onStart: () => { ending.value = access.id }, onFinish: () => { ending.value = null } })
}
</script>

<template>
  <div class="pl-page space-y-8" data-template="queue">
    <PageHeader title="Agentes" :trail="[{ title: 'Agentes' }]" lede="Ligue o Claude ou outro assistente ao laboratório. Lê o que a sua conta lê e prepara registos em seu nome.">
      <template #actions><button v-if="can.create && available" type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" class="size-4" /> Dar acesso</button></template>
    </PageHeader>

    <div v-if="!available" role="status" class="pl-banner pl-banner-warn text-sm"><p>O serviço que recebe agentes não está instalado neste servidor. Peça a quem o administra que instale o pacote laravel/mcp.</p></div>

    <div class="ag">
      <div class="grid min-w-0 gap-10">
        <section aria-labelledby="access-title">
          <header class="ag-head"><h2 id="access-title">Acessos</h2><span v-if="accesses.length" class="text-sm text-[var(--pl-muted)]">{{ counted(month.requests, 'pedido', 'pedidos') }} em 30 dias, {{ counted(month.recorded, 'registo feito', 'registos feitos') }}</span></header>
          <ul v-if="accesses.length" class="ag-list">
            <li v-for="access in ordered" :key="access.id">
              <div class="min-w-0"><strong class="block [overflow-wrap:anywhere]">{{ access.name }}</strong><small>{{ [access.mine ? null : access.person, access.writes ? 'Lê e regista' : 'Só lê', access.state === 'expired' ? `terminou a ${formatDate(access.expires_at)}` : `até ${formatDate(access.expires_at)}`].filter(Boolean).join(' · ') }}</small></div>
              <small class="ag-use">{{ access.last_used_at ? `Usado ${timeFromNow(access.last_used_at)}` : 'Ainda sem uso' }}<span v-if="access.requests" class="block">{{ counted(access.requests, 'pedido', 'pedidos') }}</span></small>
              <StatusChip :tone="states[access.state].tone">{{ states[access.state].label }}</StatusChip>
              <button type="button" class="ds-table-action" :disabled="ending === access.id" :aria-label="`Terminar o acesso ${access.name}`" @click="end(access)">Terminar</button>
            </li>
          </ul>
          <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Nenhum agente tem acesso.</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">Cada acesso serve um programa, num só laboratório e até uma data.</p><button v-if="can.create && available" type="button" class="ds-button ds-button-primary mt-2" @click="creating = true">Dar acesso</button></div>
        </section>

        <section v-if="activity.length || filters.show" aria-labelledby="activity-title">
          <header class="ag-head"><h2 id="activity-title">O que fizeram</h2><div class="pl-segmented" role="group" aria-label="Mostrar"><button v-for="[key, label] in shown" :key="label" type="button" :aria-pressed="(filters.show ?? null) === key" @click="filter(key)">{{ label }}</button></div></header>
          <ol v-if="activity.length" class="ag-activity">
            <li v-for="entry in activity" :key="entry.id">
              <time :datetime="entry.at" :title="formatDate(entry.at, true)">{{ timeFromNow(entry.at) }}</time>
              <div class="min-w-0"><p><span :title="entry.tool" class="font-medium">{{ titles[entry.tool] ?? entry.tool }}</span><strong v-if="entry.reference" class="ml-2">{{ entry.reference }}</strong></p><small v-if="asked(entry.arguments)">{{ asked(entry.arguments) }}</small><small v-if="entry.message" class="ag-why">{{ entry.message }}</small><small>{{ [entry.agent, can.everyone ? entry.person : null].filter(Boolean).join(' · ') }}</small></div>
              <StatusChip :tone="outcomeTones[entry.outcome]">{{ entry.outcome_label }}</StatusChip>
            </li>
          </ol>
          <p v-else class="py-6 text-sm text-[var(--pl-muted)]">Nada com este filtro.</p>
        </section>
      </div>

      <aside class="grid min-w-0 gap-8">
        <section v-if="available" aria-labelledby="connect-title"><header class="ag-head"><h2 id="connect-title">Ligar</h2></header><ConnectionGuide class="pt-4" :address="address" /></section>
        <section v-if="tools.length" aria-labelledby="tools-title">
          <header class="ag-head"><h2 id="tools-title">O que podem fazer</h2></header>
          <details v-for="[label, list] in [['Ler', reads], ['Registar', writes]]" :key="label" class="ag-tools"><summary>{{ label }} <span class="pl-num">{{ list.length }}</span></summary><ul><li v-for="tool in list" :key="tool.name"><strong>{{ tool.title }}</strong><small>{{ tool.name }}</small></li></ul></details>
          <details class="ag-tools"><summary>Áreas que consultam <span class="pl-num">{{ registers.length }}</span></summary><p class="pb-4 text-sm text-[var(--pl-muted)]">{{ registers.join(', ') }}.</p></details>
        </section>
        <section aria-labelledby="never-title"><header class="ag-head"><h2 id="never-title">O que nunca fazem</h2></header><ul class="ag-never"><li v-for="item in never" :key="item">{{ item }}</li></ul></section>
      </aside>
    </div>

    <AccessForm v-if="creating" :address="address" :lab-id="labId" :validity="validity" @created="router.reload({ only: ['accesses'] })" @closed="creating = false" />
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>

<style scoped>
.ag { display: grid; grid-template-columns: minmax(0, 8fr) minmax(320px, 5fr); align-items: start; gap: 48px; }
.ag-head { display: flex; min-height: 44px; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; border-bottom: 1px solid var(--pl-line-strong); padding-bottom: 8px; }
.ag-head h2 { font-size: var(--type-lead); font-weight: 600; }
.ag small { display: block; color: var(--pl-muted); font-size: var(--type-caption); overflow-wrap: anywhere; }
.ag-list > li { display: grid; grid-template-columns: minmax(0, 1fr) 124px 104px auto; align-items: center; justify-items: start; gap: 16px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; font-size: var(--type-body); }
.ag-activity > li { display: grid; grid-template-columns: 88px minmax(0, 1fr) auto; align-items: start; gap: 16px; border-bottom: 1px solid var(--pl-line); padding: 12px 0; font-size: var(--type-body); }
.ag-activity time { color: var(--pl-muted); font-size: var(--type-caption); line-height: 1.6; }
.ag-activity .ag-why { color: var(--pl-fg); }
.ag-tools { border-bottom: 1px solid var(--pl-line); }
.ag-tools summary { display: flex; min-height: 44px; cursor: pointer; align-items: center; justify-content: space-between; gap: 12px; font-size: var(--type-body); }
.ag-tools summary:hover { color: var(--pl-accent-text); }
.ag-tools ul { display: grid; gap: 10px; padding-bottom: 16px; font-size: var(--type-body); }
.ag-tools li strong { font-weight: 500; }
.ag-tools li small { font-family: var(--pl-mono); }
.ag-never li { border-bottom: 1px solid var(--pl-line); padding: 10px 0; font-size: var(--type-body); }
@media (max-width: 1099px) { .ag { grid-template-columns: minmax(0, 1fr); gap: 40px; } }
@media (max-width: 767px) {
  .ag-list > li { grid-template-columns: minmax(0, 1fr) auto; row-gap: 4px; }
  .ag-list > li > :nth-child(n + 3) { justify-self: end; }
  .ag-list > li > .ag-use { grid-row: 2; }
  .ag-list > li > button { min-height: 44px; }
  .ag-activity > li { grid-template-columns: minmax(0, 1fr) auto; row-gap: 2px; }
  .ag-activity time { grid-column: 1 / -1; }
}
</style>
