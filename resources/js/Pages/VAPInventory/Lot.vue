<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { ArrowRight, QrCode } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import InventoryUsage from '@/Components/vap-inventory/InventoryUsage.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import MaterialCertificate from '@/Components/vap-inventory/MaterialCertificate.vue'
import ReagentProvenance from '@/Components/vap-inventory/ReagentProvenance.vue'
import { reagentLabels } from '@/Support/reagentPreparation.mjs'
import LotControl from '@/Components/vap-inventory/LotControl.vue'
import LotDecision from '@/Components/vap-inventory/LotDecision.vue'
import { lotStatus } from '@/Support/inventoryLots.mjs'
import { movementReason, withUnit } from '@/Support/inventory.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  lot: { type: Object, required: true },
  revision: { type: String, required: true },
  today: { type: String, required: true },
  family: { type: Array, required: true },
  movements: { type: Array, required: true },
  history: { type: Array, required: true },
  transit: { type: Array, required: true },
  material: { type: Object, default: null }, materialVersion: Number,
  provenance: { type: Object, default: null },
  control: { type: Object, default: null },
  usage: { type: Object, default: null },
  permissions: { type: Object, required: true },
  order: { type: Object, default: null },
  supplier: { type: Object, default: null },
  supplierBlock: { type: String, default: null },
  cases: { type: Array, required: true },
  hasTransit: Boolean,
  receivedTransfer: { type: Number, default: null },
  activeCase: Boolean, identifyMaterial: Boolean,
})
const reagent = computed(() => Boolean(props.provenance && props.lot.item.reagent))
const copies = ref('1')
const labelUrl = computed(() => {
  const values = reagentLabels(props.lot.id, copies.value)
  return values && route('printBatchLabels', props.material ? { ...values, format: 'material' } : values)
})
const operation = ref(props.identifyMaterial && props.permissions.identifyMaterial ? 'identify_material' : '')
const tab = ref('decisions')
const state = computed(() => lotStatus(props.lot, props.today))
const expired = computed(() => props.lot.effective_expiry && props.lot.effective_expiry < props.today)
const held = computed(() => props.lot.release_state === 'held')
const inStock = computed(() => Number(props.lot.qty_remaining) > 0)
const mayRelease = computed(() => held.value && !props.activeCase && !props.control?.block && !props.supplierBlock && !props.provenance?.releaseBlock && !props.material?.releaseBlock && !expired.value)
const mayWithdraw = computed(() => inStock.value && (held.value || expired.value))
const units = quantity => withUnit(quantity, props.lot.item.unit)
const allLots = computed(() => route(props.material ? 'vap-inventory.reference-materials.index' : reagent.value ? 'vap-inventory.reagents.index' : 'vap-inventory.lots.index'))
const show = id => route('vap-inventory.lots.show', id)
const origin = computed(() => ({ item_id: props.lot.item.id, batch_id: props.lot.id }))
const decisions = {
  prepare: 'Preparação interna', open: 'Abertura', impact: 'Reavaliação do lote',
  identify_material: 'Material de referência', material_pending: 'Submissão do documento', material_returned: 'Devolução para correcção',
  material_approved: 'Verificação do certificado', material_withdrawn: 'Retirada do certificado',
  receipt: 'Recepção', identify: 'Identificação', hold: 'Quarentena', release: 'Libertação', report: 'Abertura de investigação',
  transfer: 'Entrada por transferência', withdraw: 'Retirada', restored: 'Reposição sob controlo', reopened: 'Reabertura da investigação',
  control: 'Controlo interno',
}
const states = { held: 'Quarentena', released: 'Libertado', withdrawn: 'Retirado' }
const advice = computed(() => {
  if (props.lot.archived) return 'O item ou armazém foi arquivado. A ficha mantém o histórico.'
  if (props.activeCase) return 'Investigação em curso. O encerramento exige uma decisão de libertação separada para voltar a utilizar o lote.'
  if (expired.value && inStock.value) return 'O prazo de validade terminou. Reveja os consumos e registe a retirada do saldo.'
  if (held.value && props.control?.block) return props.control.block
  if (held.value && props.supplierBlock) return props.supplierBlock
  if (held.value && props.material?.releaseBlock) return props.material.releaseBlock
  if (held.value && props.provenance?.releaseBlock) return props.provenance.releaseBlock
  if (held.value && props.lot.prepared) return 'Reveja os lotes de origem e registe a verificação antes de libertar esta preparação.'
  if (held.value) return 'Confirme a inspecção e documente a decisão sobre as existências em quarentena.'
  if (!inStock.value) return props.hasTransit ? 'Há uma parcela desta recepção em trânsito.' : 'Sem saldo neste armazém. O histórico mantém-se disponível.'
  return props.lot.issue_block
})
</script>

<template>
  <div class="pl-page" data-template="dossier">
    <Head :title="'Lote ' + lot.batch_number" />
    <PageHeader :crumbs="[{ title: 'Inventário', url: route('vap-inventory.items.index') }, { title: material ? 'Materiais de referência' : reagent ? 'Reagentes' : 'Lotes e validade', url: allLots }, { title: '#' + lot.id }]"
      :title="'Lote ' + lot.batch_number" :lede="[lot.item.name, lot.item.internal_code || lot.item.code, lot.warehouse.name].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip :tone="state.tone">{{ state.label }}</StatusChip>
        <StatusChip v-if="held && state.label !== 'Quarentena'" tone="wait">Quarentena</StatusChip>
      </template>
      <template #actions>
        <a v-if="!lot.archived" :href="route('printBatchLabels', { ids: lot.id, format: material ? 'material' : reagent ? 'reagent' : undefined })" class="ds-button ds-button-quiet" target="_blank" rel="noopener"><QrCode class="size-4" aria-hidden="true" /> Etiqueta QR</a>
        <Link v-if="permissions.prepare" class="ds-button ds-button-secondary" :href="route('vap-inventory.reagents.create', { source: lot.id })">Usar em preparação</Link>
        <Link v-if="permissions.transfer" class="ds-button ds-button-secondary" :href="route('vap-inventory.transfers.create', { ...origin, source_id: lot.warehouse.id })">Transferir</Link>
        <Link v-if="permissions.quality" class="ds-button ds-button-secondary" :href="route('vap-inventory.reagents.consumption.create', { ...origin, warehouse_id: lot.warehouse.id, quality: 1 })">Usar em CQ interno</Link>
        <Link v-if="permissions.consume" class="ds-button ds-button-primary" :href="route('vap-inventory.reagents.consumption.create', { ...origin, warehouse_id: lot.warehouse.id })">Registar consumo</Link>
      </template>
    </PageHeader>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-6">
        <section class="pl-panel">
          <div class="pl-panel-head flex-wrap">
            <h2 class="pl-k">Existências em {{ lot.warehouse.name }}</h2>
            <Link v-if="!lot.archived" :href="route('vap-inventory.items.show', lot.item.id)" class="ds-link text-sm">Ver item</Link>
          </div>
          <div class="grid grid-cols-2 gap-4 p-5 sm:grid-cols-3">
            <div class="col-span-2 sm:col-span-1">
              <p class="pl-k pl-muted">Saldo físico</p>
              <p class="pl-d2 pl-num mt-1">{{ units(lot.qty_remaining) }}</p>
            </div>
            <div><p class="pl-k pl-muted">{{ lot.prepared && lot.id === lot.root ? 'Preparado' : 'Recebido' }}</p><p class="pl-num mt-2">{{ units(lot.qty_received) }}</p></div>
            <div>
              <p class="pl-k pl-muted">{{ lot.opened_on ? 'Validade após abertura' : 'Validade' }}</p>
              <p class="pl-num mt-2" :class="{ 'text-[var(--pl-bad)]': expired }">{{ formatDate(lot.effective_expiry) }}</p>
              <p v-if="lot.effective_expiry && lot.effective_expiry !== lot.expiry_date" class="text-xs text-[var(--pl-muted)]">Prazo do item</p>
            </div>
          </div>
          <p v-if="lot.opened_on" class="px-5 pb-4 text-sm text-[var(--pl-muted)]">
            Aberto em {{ formatDate(lot.opened_on) }}<span v-if="lot.sealed_expiry"> · Validade original {{ formatDate(lot.sealed_expiry) }}</span>
          </p>
          <p v-if="advice" class="pl-banner mx-4 mb-4 text-sm" :class="expired || held ? 'pl-banner-warn' : ''">{{ advice }}</p>
          <div v-if="permissions.manage" class="flex flex-wrap gap-2 border-t border-[var(--pl-line)] p-4">
            <button v-if="permissions.identifyMaterial" type="button" class="ds-button ds-button-secondary" @click="operation = 'identify_material'">Identificar como material de referência</button>
            <button v-if="permissions.open" type="button" class="ds-button ds-button-secondary" @click="operation = 'open'">Registar abertura</button>
            <button v-if="mayRelease" type="button" class="ds-button ds-button-primary" @click="operation = 'release'">Libertar lote</button>
            <button v-if="lot.release_state === 'released' && (inStock || hasTransit || family.length > 1)" type="button" class="ds-button ds-button-secondary" @click="operation = 'hold'">Colocar em quarentena</button>
            <button v-if="permissions.report" type="button" class="ds-button ds-button-secondary" @click="operation = 'report'">Abrir não conformidade</button>
            <button v-if="mayWithdraw" type="button" class="ds-button ds-button-danger" @click="operation = 'withdraw'">Retirar saldo</button>
          </div>
        </section>

        <MaterialCertificate v-if="material" :key="revision" :record="material" :focus="materialVersion" :lot="lot" :revision="revision" :today="today" />
        <ReagentProvenance v-if="provenance && (provenance.prepared || provenance.outputs.length || provenance.controls.length)" :record="provenance" />

        <section v-if="family.length > 1 || transit.length" class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Parcelas do mesmo lote</h2></div>
          <Link v-for="part in family" :key="part.id" :href="show(part.id)" :aria-current="part.id === lot.id ? 'page' : undefined"
            class="pl-row flex-wrap" :class="{ 'bg-[var(--pl-layer)]': part.id === lot.id }">
            <span class="font-medium">{{ part.warehouse.name }} <span class="pl-num text-xs text-[var(--pl-muted)]">#{{ part.id }}</span></span>
            <span class="flex flex-wrap items-center gap-3"><StatusChip :tone="lotStatus(part, today).tone">{{ lotStatus(part, today).label }}</StatusChip><span class="pl-num">{{ units(part.qty_remaining) }}</span></span>
          </Link>
          <Link v-for="part in transit" :key="'transfer-' + part.id" :href="route('vap-inventory.transfers.show', part.id)" class="pl-row flex-wrap">
            <span>Em trânsito para {{ part.destination }}</span><span class="pl-num">{{ units(part.quantity) }}</span>
          </Link>
        </section>

        <section class="pl-panel min-w-0" aria-label="Histórico do lote">
          <div class="pl-tabs" role="group" aria-label="Consultar histórico">
            <button type="button" class="pl-tab" :aria-pressed="tab === 'decisions'" @click="tab = 'decisions'">Decisões · {{ history.length }}</button>
            <button v-if="permissions.ledger" type="button" class="pl-tab" :aria-pressed="tab === 'movements'" @click="tab = 'movements'">Movimentos</button>
          </div>
          <ol v-if="tab === 'decisions' || !permissions.ledger" class="divide-y divide-[var(--pl-line)]">
            <li v-for="(entry, index) in history" :key="index" class="space-y-2 p-4 text-sm">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-medium">{{ decisions[entry.action] }} · {{ states[entry.state] }}</p>
                <span class="pl-num text-xs text-[var(--pl-muted)]">{{ formatDate(entry.at, true) }}</span>
              </div>
              <p class="whitespace-pre-line break-words">{{ entry.reason }}</p>
              <p v-if="entry.evidence" class="wrap-anywhere">Verificação · {{ entry.evidence }}</p>
              <p v-if="entry.opened_on" class="text-xs text-[var(--pl-muted)]">Abertura {{ formatDate(entry.opened_on) }} · Validade de {{ formatDate(entry.previous_expiry) }} para {{ formatDate(entry.expiry_date) }}</p>
              <p v-if="entry.inspection && !entry.reason.includes(entry.inspection)" class="whitespace-pre-line break-words">{{ entry.inspection }}</p>
              <p class="text-xs text-[var(--pl-muted)]">{{ entry.actor }} · {{ entry.quantity ? 'Retirado ' + units(entry.quantity) : 'Saldo ' + units(entry.balance) }}</p>
            </li>
            <li v-if="!history.length" class="p-4 text-sm text-[var(--pl-muted)]">Sem decisões registadas para este lote.</li>
          </ol>
          <div v-else>
            <div v-for="entry in movements" :key="entry.id" class="pl-row flex-wrap gap-2">
              <div class="min-w-0">
                <p class="break-words">{{ movementReason(entry.reason || entry.name) }}</p>
                <p class="text-xs text-[var(--pl-muted)]">#{{ entry.id }} · {{ formatDate(entry.date) }} · {{ entry.actor }}</p>
              </div>
              <span class="pl-num">{{ { in: '+', out: '−', set: '=' }[entry.direction] }} {{ units(Math.abs(Number(entry.qty))) }}</span>
            </div>
            <p v-if="!movements.length" class="p-4 text-sm text-[var(--pl-muted)]">Sem movimentos neste armazém.</p>
            <div class="flex flex-wrap gap-4 border-t border-[var(--pl-line)] p-4 text-sm">
              <Link class="ds-link" :href="route('vap-inventory.reports.stock-movement', { item_id: lot.item.id, batch_id: lot.id })">Todos os movimentos deste lote</Link>
              <Link v-if="family.length > 1" class="ds-link" :href="route('vap-inventory.reports.stock-movement', { item_id: lot.item.id, origin_id: lot.root })">Movimentos de todas as parcelas</Link>
            </div>
            <p v-if="movements.length === 30" class="p-4 text-xs text-[var(--pl-muted)]">Últimos 30 movimentos neste armazém.</p>
          </div>
        </section>
        <InventoryUsage v-if="usage" :usage="usage" :origin-id="lot.root" show-equipment />
      </div>

      <aside class="grid min-w-0 content-start gap-6">
        <LotControl v-if="control" :control="control" :root="lot.root" :item-id="lot.item.id" />
        <section v-if="(reagent || material) && !lot.archived" class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Etiquetas QR</h2><span class="text-xs text-[var(--pl-muted)]">75 × 40 mm</span></div>
          <div class="grid gap-4 p-5">
            <p class="text-sm text-[var(--pl-muted)]">{{ held || expired || !inStock || lot.issue_block || !lot.effective_expiry
              ? 'A etiqueta indica “Não utilizar”. Confirme o estado antes de reimprimir.'
              : 'Volte a imprimir sempre que a abertura, a validade ou a decisão sobre o lote mudar.' }}</p>
            <div class="flex flex-wrap items-end gap-3">
              <BaseInput v-model="copies" label="Cópias" type="number" min="1" max="50" step="1" class="w-24" />
              <a v-if="labelUrl" :href="labelUrl" class="ds-button ds-button-secondary" target="_blank" rel="noopener">Imprimir etiquetas</a>
              <p v-else class="ds-field-error" role="alert">Indique entre 1 e 50 cópias.</p>
            </div>
            <a class="ds-link justify-self-start text-sm" :href="route('printBatchLabels', { ids: lot.id })" target="_blank" rel="noopener">Etiqueta compacta · 50 × 25 mm</a>
          </div>
        </section>
        <section class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Origem</h2></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Entrada</dt><dd>{{ formatDate(lot.received_date) }}</dd></div>
            <div v-if="receivedTransfer" class="pl-fact"><dt>Transferência</dt><dd><Link class="ds-link" :href="route('vap-inventory.transfers.show', receivedTransfer)">TRF-{{ receivedTransfer }}</Link></dd></div>
            <div v-if="lot.root !== lot.id" class="pl-fact"><dt>Lote de origem</dt><dd><Link class="ds-link" :href="show(lot.root)">#{{ lot.root }}</Link></dd></div>
            <div v-if="order" class="pl-fact"><dt>Pedido</dt><dd>
              <Link v-if="!order.archived" class="ds-link" :href="route('vap-inventory.orders.show', order.id)">{{ order.reference || '#' + order.id }}</Link>
              <span v-else>{{ order.reference }} · arquivado</span>
            </dd></div>
            <div v-if="supplier" class="pl-fact"><dt>Fornecedor</dt><dd><Link class="ds-link" :href="supplier.url">{{ supplier.name }}</Link></dd></div>
            <div v-if="supplier?.assessment" class="pl-fact"><dt>Qualificação na compra</dt><dd>{{ supplier.assessment }}</dd></div>
            <div v-if="lot.expiry_date && lot.expiry_date !== lot.effective_expiry" class="pl-fact"><dt>Validade no lote</dt><dd>{{ formatDate(lot.expiry_date) }}</dd></div>
          </dl>
          <p v-if="supplierBlock && advice !== supplierBlock" class="pl-banner pl-banner-warn m-4 text-sm">{{ supplierBlock }}</p>
          <Link v-if="permissions.repeat" class="pl-row ds-link" :href="route('vap-inventory.reagents.create', { repeat: lot.root })">
            Nova preparação deste reagente <ArrowRight class="size-4" aria-hidden="true" />
          </Link>
          <Link v-if="permissions.replenish" class="pl-row ds-link" :href="route('vap-inventory.needs.create', { item_id: lot.item.id })">Pedir reposição <ArrowRight class="size-4" aria-hidden="true" /></Link>
        </section>
        <section v-if="cases.length || activeCase" class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Não conformidades</h2></div>
          <Link v-for="record in cases" :key="record.id" class="pl-row flex-wrap gap-2" :href="route('vap_non_conformities.show', record.id)">
            <span class="min-w-0 flex-1"><span class="ds-link">{{ record.nc_number }}</span><span class="block break-words text-xs">{{ record.title }}</span></span>
            <StatusChip :tone="record.status === 'closed' ? 'done' : 'wait'">{{ record.status === 'closed' ? 'Encerrada' : record.verified ? 'Verificada' : 'Em curso' }}</StatusChip>
          </Link>
          <p v-if="!cases.length" class="p-4 text-sm">Existe uma investigação em curso.</p>
        </section>
      </aside>
    </div>
    <LotDecision v-if="operation" :operation="operation" :lot="lot" :revision="revision" :today="today" :supplier="permissions.supplier ? supplier : null"
      :family-count="family.length" :has-transit="hasTransit" @close="operation = ''" />
  </div>
</template>
