<template>
  <div class="pl-page" data-template="dossier">
    <PageHeader
      :crumbs="[{ title: 'Inventário' }, { title: 'Itens', url: route('vap-inventory.items.index') }, { title: item.name }]"
      :title="item.name"
      :lede="lede"
    >
      <template #badges>
        <StatusChip :tone="itemStatus(item.status).tone">{{ itemStatus(item.status).label }}</StatusChip>
        <StatusChip v-if="item.reagent_expiry_date" :tone="expiryTone">{{ expiryText }}</StatusChip>
        <StatusChip v-if="metrologyStatuses[metrologyStatus]" :tone="metrologyStatuses[metrologyStatus].tone">{{ metrologyStatuses[metrologyStatus].label }}</StatusChip>
      </template>
      <template #actions>
        <Link v-if="canReport" :href="route('vap_non_conformities.create', { inventory_item: item.id })" class="ds-button ds-button-quiet">Abrir não conformidade</Link>
        <Link :href="route('vap_labels.labels.index', { records: isEquipment ? 'equipment' : 'reagent', pick: item.id })" class="ds-button ds-button-quiet">Imprimir etiqueta</Link>
        <Link v-if="canEdit" :href="route('vap-inventory.items.edit', item.id)" class="ds-button ds-button-secondary">Modificar</Link>
      </template>
    </PageHeader>

    <section v-if="!isEquipment" class="pl-panel mb-6" aria-labelledby="item-balance-title">
      <div class="pl-panel-head">
        <h2 id="item-balance-title" class="pl-k">Saldo</h2>
        <div class="flex flex-wrap items-center gap-1">
          <button v-if="canAdjust && inventory.length" type="button" class="ds-table-action" @click="adjustStockModal = true">Ajustar</button>
          <button v-if="hasPermission('add_itransfers') && totalStock > 0" type="button" class="ds-table-action" @click="transferStockModal = true">Transferir</button>
          <button v-if="hasPermission('add_reagent_consumption') && (item.is_reagent || isReagent)" type="button" class="ds-table-action" @click="consumeReagentModal = true">Registar consumo</button>
        </div>
      </div>
      <div class="grid lg:grid-cols-[minmax(0,20rem)_minmax(0,1fr)]">
        <div class="grid content-start">
          <div class="grid gap-3 p-5">
            <p class="pl-d1 pl-num" :class="{ 'text-[var(--pl-bad)]': stock.status === 'out_of_stock' }">{{ formatQuantity(totalStock) }}<span class="ml-2 text-base font-normal text-[var(--pl-muted)]">{{ unitCode }}</span></p>
            <span v-if="meter" class="pl-level" :data-level="stockStatuses[stock.status].level" aria-hidden="true"><i :style="{ width: `${meter.fill}%` }" /><b :style="{ left: `${meter.mark}%` }" /></span>
            <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
              <StatusChip :tone="stockStatuses[stock.status].tone">{{ stockStatuses[stock.status].label }}</StatusChip>
              <span v-if="stock.reorder" class="text-[var(--pl-muted)]">Repor a {{ withUnit(stock.reorder, unitCode) }}</span>
            </p>
          </div>
          <dl class="pl-facts border-t border-[var(--pl-line)]">
            <div v-for="fact in stockFacts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd class="pl-num">{{ fact.value }}</dd></div>
          </dl>
        </div>
        <div class="min-w-0 border-t border-[var(--pl-line)] p-4 lg:border-l lg:border-t-0">
          <PlanoChart v-if="history.length > 1" kind="area" label="Saldo do item por dia" :categories="history.map(day => shortDay(day.date))" :series="[{ name: 'Saldo', data: history.map(day => day.balance) }]"
            format="decimal" :unit="unitCode" :reference="stock.reorder ? { value: stock.reorder, label: 'Reposição', tone: 'warn' } : null" :height="250" />
          <div v-else class="ds-empty-state grid h-full min-h-40 content-center justify-items-start gap-2 p-6">
            <span class="pl-k">Sem movimentos em {{ forecast.window_days }} dias</span>
            <p class="text-sm text-[var(--pl-muted)]">Com consumos registados, aparecem aqui a evolução do saldo e a data em que o item acaba.</p>
          </div>
        </div>
      </div>
    </section>

    <section v-else class="pl-panel mb-6" aria-labelledby="item-calibration-title">
      <div class="pl-panel-head">
        <h2 id="item-calibration-title" class="pl-k">Calibração e metrologia</h2>
        <div class="flex flex-wrap gap-3">
          <Link v-if="hasPermission('add_calibrations')" :href="route('calibration.jobs.create', { item: item.id })" class="ds-table-action">Calibrar cá dentro</Link>
          <button v-if="canCalibrate" type="button" class="ds-table-action" @click="recordCalibrationModal = true">Registar calibração</button>
        </div>
      </div>
      <div class="grid lg:grid-cols-[minmax(0,20rem)_minmax(0,1fr)]">
        <div class="grid content-start gap-3 p-5">
          <template v-if="calibrationFacts.days !== null">
            <p class="pl-d1 pl-num" :class="{ 'text-[var(--pl-bad)]': calibrationFacts.overdue }">{{ Math.abs(calibrationFacts.days) }}<span class="ml-2 text-base font-normal text-[var(--pl-muted)]">{{ Math.abs(calibrationFacts.days) === 1 ? 'dia' : 'dias' }} {{ calibrationFacts.overdue ? 'de atraso' : 'até calibrar' }}</span></p>
            <p class="text-sm text-[var(--pl-muted)]">Próxima calibração a {{ formatDate(item.next_calibration_date) }}</p>
          </template>
          <template v-else>
            <p class="pl-d2">Sem calibração marcada</p>
            <p class="text-sm text-[var(--pl-muted)]">Registe a primeira calibração para o equipamento entrar no calendário metrológico.</p>
          </template>
        </div>
        <dl class="pl-facts border-t border-[var(--pl-line)] lg:border-l lg:border-t-0">
          <div v-for="fact in metrologyFacts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd>{{ fact.value }}</dd></div>
        </dl>
      </div>
      <p v-if="item.metrology_notes" class="border-t border-[var(--pl-line)] p-5 text-sm">{{ item.metrology_notes }}</p>
    </section>

    <div class="pl-dossier-grid">
      <div class="min-w-0">
        <TabGroup>
          <TabList class="pl-tabs mb-6" aria-label="Registo do item">
            <Tab v-for="tab in tabs" :key="tab.key" v-slot="{ selected }" as="template"><button type="button" class="pl-tab" :aria-selected="selected">{{ tab.label }}<span class="pl-num">{{ tab.count }}</span></button></Tab>
          </TabList>

          <TabPanels>
            <TabPanel v-if="isEquipment">
              <section class="pl-panel" aria-labelledby="item-calibrations-title">
                <div class="pl-panel-head"><h2 id="item-calibrations-title" class="pl-k">Calibrações registadas</h2></div>
                <template v-if="calibration?.history?.length">
                  <Link v-for="task in calibration.history" :key="task.id" :href="route('vap-maintenance.tasks.show', task.id)" class="pl-row items-start hover:bg-[var(--pl-layer)]">
                    <span class="grid min-w-0 gap-1">
                      <span class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="pl-num font-medium">{{ formatDate(task.date) }}</span>
                        <StatusChip :tone="calibrationResult(task.status).tone">{{ calibrationResult(task.status).label }}</StatusChip>
                      </span>
                      <span class="text-sm text-[var(--pl-muted)]">{{ task.result }}</span>
                    </span>
                    <span class="grid shrink-0 justify-items-end gap-1 text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ task.number }}</span><span v-if="task.certificate">Certificado {{ task.certificate }}</span></span>
                  </Link>
                </template>
                <EmptyPanel v-else title="Nenhuma calibração registada" text="Cada calibração fica aqui com o resultado, o certificado e quem a executou." />
              </section>
            </TabPanel>

            <TabPanel>
              <section class="pl-panel" aria-labelledby="item-stock-title">
                <div class="pl-panel-head">
                  <h2 id="item-stock-title" class="pl-k">Existências por armazém</h2>
                  <button v-if="isEquipment && canAdjust && inventory.length" type="button" class="ds-table-action" @click="adjustStockModal = true">Ajustar</button>
                  <button v-if="isEquipment && hasPermission('add_itransfers') && totalStock > 0" type="button" class="ds-table-action" @click="transferStockModal = true">Transferir</button>
                </div>
                <template v-if="positions.length">
                  <article v-for="position in positions" :key="position.id" class="border-b border-[var(--pl-line)] last:border-b-0">
                    <div class="grid gap-x-6 gap-y-3 p-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,14rem)_auto] sm:items-center">
                      <div class="min-w-0">
                        <h3 class="font-medium">{{ position.warehouse?.name || 'Armazém' }}</h3>
                        <p class="text-xs text-[var(--pl-muted)]">{{ position.warehouse?.location?.name || 'Sem localização' }}<template v-if="position.warehouse?.is_refrigerated"> · refrigerado</template></p>
                      </div>
                      <div class="grid gap-1.5">
                        <span class="flex flex-wrap items-baseline justify-between gap-x-3"><span class="pl-num font-medium">{{ withUnit(position.qty_available, unitCode) }}</span><span v-if="Number(position.reorder_point)" class="pl-num text-xs text-[var(--pl-muted)]">mín. {{ formatQuantity(position.min_stock_level) }} · repor a {{ formatQuantity(position.reorder_point) }}</span></span>
                        <span v-if="position.meter" class="pl-level" :data-level="stockStatuses[position.status].level" aria-hidden="true"><i :style="{ width: `${position.meter.fill}%` }" /><b :style="{ left: `${position.meter.mark}%` }" /></span>
                      </div>
                      <div class="sm:w-36"><StatusChip v-if="!isEquipment" :tone="stockStatuses[position.status].tone">{{ stockStatuses[position.status].label }}</StatusChip></div>
                    </div>
                    <ul v-if="position.lots.length" class="border-t border-[var(--pl-line)] bg-[var(--pl-layer)]">
                      <li v-for="lot in position.lots" :key="lot.id" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-[var(--pl-line)] px-4 py-2.5 text-sm last:border-b-0">
                        <span>Lote <span class="pl-num font-medium">{{ lot.batch_number }}</span></span>
                        <span class="flex flex-wrap items-baseline gap-x-4">
                          <span v-if="lot.expiry_date" :class="lot.expired ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ lot.expired ? 'Venceu a' : 'Até' }} {{ formatDate(lot.expiry_date) }}</span>
                          <span class="pl-num">{{ withUnit(lot.qty_remaining, unitCode) }}</span>
                        </span>
                      </li>
                    </ul>
                  </article>
                </template>
                <EmptyPanel v-else title="Sem existências neste laboratório" text="Este item ainda não está associado a um armazém. A entrada faz-se ao receber um pedido de compra." />
              </section>
            </TabPanel>

            <TabPanel>
              <section class="pl-panel" aria-labelledby="item-movements-title">
                <div class="pl-panel-head">
                  <h2 id="item-movements-title" class="pl-k">Movimentos recentes</h2>
                  <span v-if="recentTransactions.length === 50" class="pl-k pl-faint">Últimos 50</span>
                </div>
                <DataTable v-if="recentTransactions.length">
                  <thead>
                    <tr>
                      <th scope="col">Data</th>
                      <th scope="col">Movimento</th>
                      <th scope="col" class="text-right">Quantidade</th>
                      <th scope="col">Armazém</th>
                      <th scope="col">Quem</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="transaction in recentTransactions" :key="transaction.id">
                      <td class="pl-num whitespace-nowrap">{{ formatDate(transaction.created_at, true) }}</td>
                      <td>
                        <span class="block">{{ movement(transaction).label }}</span>
                        <span v-if="transaction.reason && transaction.reason !== movement(transaction).label" class="block text-xs text-[var(--pl-muted)]">{{ movementReason(transaction.reason) }}</span>
                      </td>
                      <td class="pl-num whitespace-nowrap text-right font-medium" :class="movement(transaction).ink">{{ movement(transaction).sign }}{{ formatQuantity(transaction.qty) }}</td>
                      <td>{{ transaction.warehouse?.name || '—' }}</td>
                      <td>{{ transaction.user?.name || '—' }}</td>
                    </tr>
                  </tbody>
                </DataTable>
                <EmptyPanel v-else title="Sem movimentos" text="Entradas, ajustes, consumos e transferências deste item aparecem aqui." />
              </section>
            </TabPanel>

            <TabPanel>
              <div class="grid gap-6">
                <section class="pl-panel" aria-labelledby="item-orders-title">
                  <div class="pl-panel-head">
                    <h2 id="item-orders-title" class="pl-k">Pedidos de compra</h2>
                    <Link v-if="hasPermission('add_iorders')" :href="orderUrl" class="ds-table-action">Criar pedido</Link>
                  </div>
                  <template v-if="recentOrders.length">
                    <Link v-for="order in recentOrders" :key="`${order.id}-${order.pivot?.warehouse_id}`" :href="route('vap-inventory.orders.show', order.id)" class="pl-row hover:bg-[var(--pl-layer)]">
                      <span class="min-w-0">
                        <span class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="pl-num font-medium">{{ order.reference || `Pedido ${order.id}` }}</span><StatusChip :tone="orderStatus(order.status).tone">{{ orderStatus(order.status).label }}</StatusChip></span>
                        <span class="block text-xs text-[var(--pl-muted)]">{{ order.supplier?.name || 'Sem fornecedor' }} · {{ formatDate(order.date || order.created_at) }}</span>
                      </span>
                      <span class="pl-num shrink-0">{{ withUnit(order.pivot?.qty, unitCode) }}</span>
                    </Link>
                  </template>
                  <EmptyPanel v-else title="Nenhum pedido" text="Os pedidos de compra que incluem este item aparecem aqui, com o estado da entrega." />
                </section>
                <section v-if="recentTransfers.length" class="pl-panel" aria-labelledby="item-transfers-title">
                  <div class="pl-panel-head"><h2 id="item-transfers-title" class="pl-k">Transferências</h2></div>
                  <Link v-for="transfer in recentTransfers" :key="transfer.id" :href="route('vap-inventory.transfers.show', transfer.id)" class="pl-row hover:bg-[var(--pl-layer)]">
                    <span class="min-w-0">
                      <span class="flex flex-wrap items-center gap-x-3 gap-y-1"><span>{{ transfer.source?.name }} → {{ transfer.destination?.name }}</span><StatusChip :tone="transfer.received_date ? 'ok' : 'run'">{{ transfer.received_date ? 'Recebida' : 'Em trânsito' }}</StatusChip></span>
                      <span class="block text-xs text-[var(--pl-muted)]">{{ transfer.received_date ? `Recebida a ${formatDate(transfer.received_date)}` : `Saiu a ${formatDate(transfer.sent_date)}` }}</span>
                    </span>
                    <span class="pl-num shrink-0">{{ withUnit(transfer.qty, unitCode) }}</span>
                  </Link>
                </section>
              </div>
            </TabPanel>

            <TabPanel v-if="!isEquipment">
              <section class="pl-panel" aria-labelledby="item-consumption-title">
                <div class="pl-panel-head"><h2 id="item-consumption-title" class="pl-k">Consumos</h2></div>
                <template v-if="recentConsumptions.length">
                  <div v-for="consumption in recentConsumptions" :key="consumption.id" class="pl-row">
                    <span class="min-w-0">
                      <span class="block" :class="{ 'text-[var(--pl-muted)]': consumption.reversal }">{{ consumption.reversal ? `Consumo revertido: ${withUnit(consumption.quantity_used, unitCode)}` : withUnit(consumption.quantity_used, unitCode) }}</span>
                      <span class="block text-xs text-[var(--pl-muted)]">{{ [consumption.used_by, consumption.project].filter(Boolean).join(' · ') }}</span>
                    </span>
                    <span class="pl-num shrink-0 text-xs text-[var(--pl-muted)]">{{ formatDate(consumption.used_at || consumption.date, true) }}</span>
                  </div>
                </template>
                <EmptyPanel v-else title="Nenhum consumo registado" text="Cada consumo fica aqui com quem usou, quanto e para quê. É o que permite calcular quando o item acaba." />
              </section>
            </TabPanel>

            <TabPanel>
              <section class="pl-panel" aria-labelledby="item-documents-title">
                <div class="pl-panel-head">
                  <h2 id="item-documents-title" class="pl-k">Documentos</h2>
                  <span class="pl-k pl-faint">{{ documents.length }} {{ documents.length === 1 ? 'ficheiro' : 'ficheiros' }}</span>
                </div>

                <p v-if="documentMessage" :role="documentFailed ? 'alert' : 'status'" class="border-b border-[var(--pl-line)] px-4 py-3 text-sm" :class="{ 'text-[var(--pl-bad)]': documentFailed }">{{ documentMessage }}</p>

                <template v-if="documents.length">
                  <div v-for="document in documents" :key="document.id || document.name" class="pl-row">
                    <span class="min-w-0">
                      <span class="block truncate font-medium">{{ document.name }}<span v-if="document.archived" class="text-xs font-normal text-[var(--pl-muted)]"> · Arquivado</span></span>
                      <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ (document.extension || document.name.split('.').pop() || 'ficheiro').toUpperCase() }} · {{ readableFileSize(document.size) }}</span>
                    </span>
                    <span class="flex items-center gap-1">
                      <button type="button" class="ds-table-action" title="Descarregar" @click="downloadAttachment(document)">
                        <CloudArrowDownIcon class="h-4 w-4" aria-hidden="true" />
                        Descarregar
                      </button>
                      <button v-if="canEdit && !document.archived" type="button" class="ds-table-action" title="Arquivar documento" :disabled="documentProcessing" @click="deleteAttachment(item.id, document.id)">
                        <ArchiveBoxIcon class="h-4 w-4" aria-hidden="true" />
                        Arquivar
                      </button>
                      <button v-if="canEdit && document.archived" type="button" class="ds-table-action" :disabled="documentProcessing" @click="restoreAttachment(document.id)">
                        <ArrowUturnLeftIcon class="h-4 w-4" aria-hidden="true" />
                        Restaurar
                      </button>
                    </span>
                  </div>
                </template>
                <EmptyPanel v-else title="Nenhum documento associado" text="Adicione certificados, fichas de segurança ou evidência técnica ao modificar o item." />
              </section>
            </TabPanel>
          </TabPanels>
        </TabGroup>
      </div>

      <aside class="grid min-w-0 content-start gap-6">
        <section class="pl-panel" aria-labelledby="item-identity-title">
          <div class="pl-panel-head"><h2 id="item-identity-title" class="pl-k">Identificação</h2></div>
          <dl class="pl-facts">
            <div v-for="field in identificationFields" :key="field.label" class="pl-fact"><dt>{{ field.label }}</dt><dd class="pl-num">{{ field.value }}</dd></div>
            <div v-for="field in overviewFields" :key="field.label" class="pl-fact"><dt>{{ field.label }}</dt><dd>{{ field.value }}</dd></div>
          </dl>
          <p v-if="item.description" class="border-t border-[var(--pl-line)] p-4 text-sm">{{ item.description }}</p>
        </section>

        <section v-if="controlFields.length" class="pl-panel" aria-labelledby="item-control-title">
          <div class="pl-panel-head"><h2 id="item-control-title" class="pl-k">Custos e conservação</h2></div>
          <dl class="pl-facts">
            <div v-for="field in controlFields" :key="field.label" class="pl-fact"><dt>{{ field.label }}</dt><dd>{{ field.value }}</dd></div>
          </dl>
        </section>

        <section v-if="hasTechnicalSpecs" class="pl-panel" aria-labelledby="item-specs-title">
          <div class="pl-panel-head"><h2 id="item-specs-title" class="pl-k">Especificações técnicas</h2></div>
          <dl class="pl-facts">
            <div v-for="field in technicalSpecFields" :key="field.label" class="pl-fact"><dt>{{ field.label }}</dt><dd>{{ field.value }}</dd></div>
          </dl>
        </section>
      </aside>
    </div>

    <NextStepBar>
      {{ nextStep.text }}
      <template v-if="nextStep.action" #actions>
        <button v-if="nextStep.action === 'calibration'" type="button" class="ds-button ds-button-primary" @click="recordCalibrationModal = true">Registar calibração</button>
        <Link v-else-if="nextStep.action === 'order'" :href="orderUrl" class="ds-button ds-button-primary">Criar pedido</Link>
        <Link v-else-if="nextStep.action === 'need'" :href="needUrl" class="ds-button ds-button-primary">Pedir reposição</Link>
        <button v-else-if="nextStep.action === 'consume'" type="button" class="ds-button ds-button-primary" @click="consumeReagentModal = true">Registar consumo</button>
        <button v-else type="button" class="ds-button ds-button-primary" @click="adjustStockModal = true">Ajustar existências</button>
      </template>
    </NextStepBar>

    <AdjustStockModal
      :show="adjustStockModal"
      :item="item"
      :inventory="inventory"
      @close="adjustStockModal = false"
      @success="adjustStockModal = false"
    />

    <TransferStockModal
      :show="transferStockModal"
      :item="item"
      :inventory="inventory"
      :warehouses="warehouses"
      @close="transferStockModal = false"
      @success="transferStockModal = false"
    />

    <ConsumeReagentModal
      v-if="item.is_reagent || isReagent"
      :show="consumeReagentModal"
      :item="item"
      :inventory="inventory"
      :expired="expiryFacts.expired"
      @close="consumeReagentModal = false"
      @success="consumeReagentModal = false"
    />

    <RecordCalibrationModal
      v-if="canCalibrate"
      :show="recordCalibrationModal"
      :item="item"
      :calibration="calibration"
      @close="recordCalibrationModal = false"
      @success="recordCalibrationModal = false"
    />
  </div>
</template>

<script setup>
import { computed, h, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { TabGroup, TabList, Tab, TabPanels, TabPanel } from '@headlessui/vue'
import {
  Archive as ArchiveBoxIcon,
  Undo2 as ArrowUturnLeftIcon,
  CloudDownload as CloudArrowDownIcon,
} from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import AdjustStockModal from '@/Components/vap-inventory/AdjustStockModal.vue'
import TransferStockModal from '@/Components/vap-inventory/TransferStockModal.vue'
import ConsumeReagentModal from '@/Components/vap-inventory/ConsumeReagentModal.vue'
import RecordCalibrationModal from '@/Components/vap-inventory/RecordCalibrationModal.vue'
import { usePermission } from '@/Composables/usePermissions'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import { itemStatus, itemStock, metrologyStatuses, movementReason, orderStatus, runsOutOn, stockLasts, stockMeter, stockStatus, stockStatuses, usableLots, withUnit } from '@/Support/inventory.mjs'
import { counted, daysUntil, formatCurrency, formatDate, formatQuantity } from '@/Utils/presentation.mjs'

/**
 * Inventory item dossier (Plano). A material opens on its balance: how much there is,
 * how long it lasts and when to reorder. Equipment opens on its calibration instead.
 * The next-step bar points at the one thing the item needs now.
 */
const { hasPermission } = usePermission()

const props = defineProps({
  item: { type: Object, required: true },
  canEdit: { type: Boolean, default: false },
  canAdjust: { type: Boolean, default: false },
  canReport: { type: Boolean, default: false },
  inventory: { type: Array, default: () => [] },
  warehouses: { type: Array, default: () => [] },
  /** { daily_use, days_left, window_days, suggested_order, history: [{ date, balance }] } */
  forecast: { type: Object, default: () => ({ history: [] }) },
  /** Equipment only: { can_record, kinds, suppliers, history } */
  calibration: { type: Object, default: null },
  recentTransactions: { type: Array, default: () => [] },
  recentOrders: { type: Array, default: () => [] },
  recentTransfers: { type: Array, default: () => [] },
  recentConsumptions: { type: Array, default: () => [] },
  totalStock: { type: [Number, String], default: 0 },
  isReagent: Boolean,
  isExpired: Boolean,
  daysToExpiry: Number,
  needsCalibration: Boolean,
  calibrationStatus: String,
  metrologyStatus: String,
  isMetrologicallyReady: Boolean,
  documents: { type: Array, default: () => [] },
  charts: { type: Object, default: () => ({}) },
})

const EmptyPanel = ({ title, text }) => h('div', { class: 'ds-empty-state m-4 grid justify-items-start gap-2 p-6' }, [
  h('span', { class: 'pl-k' }, title),
  h('p', { class: 'text-sm text-[var(--pl-muted)]' }, text),
])
EmptyPanel.props = ['title', 'text']

const isEquipment = computed(() => props.item.category?.inventory_type === 'equipment')
const canCalibrate = computed(() => Boolean(props.calibration?.can_record))

const adjustStockModal = ref(false)
const transferStockModal = ref(false)
const consumeReagentModal = ref(false)
const recordCalibrationModal = ref(false)

// --- Stock -------------------------------------------------------------------
const unitCode = computed(() => props.item.unit?.code || '')
const stock = computed(() => itemStock(props.inventory))
const meter = computed(() => stockMeter(stock.value))
const history = computed(() => props.forecast?.history ?? [])
const shortDay = date => date.slice(5).split('-').reverse().join('/')
const positions = computed(() => props.inventory.map(position => ({
  ...position,
  status: stockStatus(position),
  meter: stockMeter({ available: position.qty_available, reorder: position.reorder_point }),
  lots: usableLots(position),
})))
const openOrders = computed(() => props.recentOrders.filter(order => orderStatus(order.status).open))
const ordered = computed(() => openOrders.value.reduce((total, order) => total + Number(order.pivot?.qty ?? 0), 0))

const stockFacts = computed(() => {
  const lastDay = runsOutOn(props.forecast?.days_left)
  return [
    { label: 'Uso por dia', value: props.forecast?.daily_use ? withUnit(Number(props.forecast.daily_use).toFixed(2), unitCode.value) : 'Sem consumos suficientes' },
    lastDay && Number(props.totalStock) > 0 ? { label: 'Acaba por volta de', value: formatDate(lastDay) } : null,
    ordered.value ? { label: 'A caminho', value: withUnit(ordered.value, unitCode.value) } : null,
    props.forecast?.suggested_order ? { label: 'Encomenda sugerida', value: withUnit(props.forecast.suggested_order, unitCode.value) } : null,
  ].filter(Boolean)
})

const line = computed(() => ({ items: [{ item_id: props.item.id, ...(props.forecast?.suggested_order ? { qty: props.forecast.suggested_order } : {}) }] }))
const orderUrl = computed(() => route('vap-inventory.orders.create', line.value))
const needUrl = computed(() => route('vap-inventory.needs.create', line.value))

// The controller sends the model's expiry and calibration state as separate props.
const expiryFacts = computed(() => ({
  expired: Boolean(props.isExpired),
  days: daysUntil(props.item.reagent_expiry_date),
}))
const calibrationFacts = computed(() => ({
  overdue: Boolean(props.needsCalibration),
  days: daysUntil(props.item.next_calibration_date),
}))
const expiryTone = computed(() => expiryFacts.value.expired ? 'bad' : expiryFacts.value.days <= 60 ? 'wait' : 'ok')
const expiryText = computed(() => {
  const { expired, days } = expiryFacts.value
  if (expired) return 'Fora de validade'
  return days === 0 ? 'Vence hoje' : days <= 60 ? `Vence em ${counted(days, 'dia')}` : 'Dentro da validade'
})

const metrologyFacts = computed(() => [
  { label: 'Última calibração', value: props.item.last_calibration_date ? formatDate(props.item.last_calibration_date) : 'Nunca' },
  { label: 'Estado metrológico', value: metrologyStatuses[props.metrologyStatus]?.label ?? 'Sem controlo metrológico' },
  { label: 'Incerteza', value: props.item.metrological_uncertainty_value ? `${formatQuantity(props.item.metrological_uncertainty_value)} ${props.item.metrological_uncertainty_unit || ''}`.trim() : 'Por indicar' },
  { label: 'Rastreabilidade', value: props.item.metrological_traceability_reference || 'Por indicar' },
  props.item.metrology_review_due_at ? { label: 'Próxima revisão', value: formatDate(props.item.metrology_review_due_at) } : null,
].filter(Boolean))
const calibrationResult = status => ({ approved: { label: 'Aprovada', tone: 'ok' }, rejected: { label: 'Reprovada', tone: 'bad' } }[status] ?? { label: 'Concluída', tone: 'neutral' })

const hasTechnicalSpecs = computed(() => {
  return props.item.resolution || props.item.precision || props.item.range ||
         props.item.firmware || props.item.software ||
         props.item.metrological_uncertainty_value || props.item.metrological_traceability_reference
})

const overviewFields = computed(() => [
  { label: 'Categoria', value: props.item.category?.name || '—' },
  { label: 'Tipo', value: props.item.type?.name || '—' },
  { label: 'Unidade', value: props.item.unit?.code || '—' },
  { label: 'Fornecedor', value: props.item.supplier?.name || '—' },
  { label: 'Marca', value: props.item.brand || '—' },
  { label: 'Modelo', value: props.item.model || '—' },
].filter(field => field.value !== '—'))

const identificationFields = computed(() => [
  { label: 'Código principal', value: props.item.code || '—' },
  { label: 'Código interno', value: props.item.internal_code || '—' },
  { label: 'Código de barras', value: props.item.barcode || '—' },
  isEquipment.value ? { label: 'Número de série', value: props.item.serial_number || '—' } : null,
  props.isReagent ? { label: 'Lote', value: props.item.lot || '—' } : null,
].filter(field => field && field.value !== '—'))

const technicalSpecFields = computed(() => [
  props.item.resolution ? { label: 'Resolução', value: props.item.resolution } : null,
  props.item.precision ? { label: 'Precisão', value: props.item.precision } : null,
  props.item.range ? { label: 'Alcance / gama', value: props.item.range } : null,
  props.item.firmware ? { label: 'Firmware', value: props.item.firmware } : null,
  props.item.software ? { label: 'Software', value: props.item.software } : null,
  props.item.metrological_uncertainty_value
    ? {
        label: 'Incerteza metrológica',
        value: `${props.item.metrological_uncertainty_value} ${props.item.metrological_uncertainty_unit || ''}`.trim(),
      }
    : null,
  props.item.metrological_traceability_reference
    ? { label: 'Rastreabilidade metrológica', value: props.item.metrological_traceability_reference }
    : null,
].filter(Boolean))


const controlFields = computed(() => [
  Number(props.item.standard_cost) ? { label: 'Custo padrão', value: formatCurrency(props.item.standard_cost) } : null,
  Number(props.item.last_purchase_price) ? { label: 'Último preço', value: formatCurrency(props.item.last_purchase_price) } : null,
  Number(props.item.reorder_qty) ? { label: 'Quantidade a encomendar', value: withUnit(props.item.reorder_qty, unitCode.value) } : null,
  props.item.reagent_expiry_date ? { label: 'Validade', value: formatDate(props.item.reagent_expiry_date) } : null,
  props.isReagent ? { label: 'Aberto a', value: props.item.reagent_open_date ? formatDate(props.item.reagent_open_date) : 'Ainda fechado' } : null,
  isEquipment.value ? null : { label: 'Ficha de segurança', value: props.item.has_safety_documentation ? 'Disponível' : 'Não indicada' },
  isEquipment.value ? null : { label: 'Refrigeração', value: props.item.refrigerated ? 'Obrigatória' : 'Não precisa' },
].filter(Boolean))

const tabs = computed(() => [
  isEquipment.value ? { key: 'calibrations', label: 'Calibrações', count: props.calibration?.history?.length ?? 0 } : null,
  { key: 'stock', label: 'Existências', count: props.inventory.length },
  { key: 'movements', label: 'Movimentos', count: props.recentTransactions.length },
  { key: 'orders', label: 'Pedidos e transferências', count: props.recentOrders.length + props.recentTransfers.length },
  isEquipment.value ? null : { key: 'consumption', label: 'Consumos', count: props.recentConsumptions.length },
  { key: 'documents', label: 'Documentos', count: props.documents.length },
].filter(Boolean))

const lede = computed(() => [
  props.item.category?.name || 'Sem categoria',
  props.item.internal_code || props.item.code,
  isEquipment.value ? [props.item.brand, props.item.model].filter(Boolean).join(' ') : stockLasts(props.forecast?.days_left),
].filter(Boolean).join(' · '))

// --- Movements ---------------------------------------------------------------
const movementLabels = {
  stock_in: 'Entrada', stock_out: 'Saída', stock_transfer: 'Transferência', transfer_in: 'Chegou de outro armazém', transfer_out: 'Saiu para outro armazém',
  stock_adjustment_add: 'Ajuste: entrou', stock_adjustment_remove: 'Ajuste: saiu', stock_adjustment_set: 'Saldo corrigido',
  consumption: 'Consumo', consumption_reversal: 'Consumo revertido',
}
function movement(transaction) {
  const type = transaction.type?.code
  const adds = type === 'consumption_reversal' || transaction.is_addition || /_(in|add)$/.test(type ?? '')
  const takes = type === 'consumption' || transaction.is_deduction || /_(out|remove)$/.test(type ?? '')
  return {
    label: movementLabels[type] ?? transaction.type?.name ?? 'Movimento',
    sign: adds ? '+' : takes ? '−' : '= ',
    ink: adds ? 'text-[var(--pl-ok)]' : takes ? 'text-[var(--pl-bad)]' : '',
  }
}

/** The single next action for this item, in order of urgency. */
const nextStep = computed(() => {
  if (isEquipment.value) {
    const { overdue, days } = calibrationFacts.value
    const action = canCalibrate.value ? 'calibration' : null
    if (overdue) return { action, text: `Calibração em falta desde ${formatDate(props.item.next_calibration_date)}. Não use o equipamento em ensaios até a registar.` }
    if (days !== null && days <= 30) return { action, text: `Calibração prevista para ${formatDate(props.item.next_calibration_date)}. Registe-a quando tiver o certificado.` }
    if (days === null) return { action, text: 'Este equipamento não tem calibração marcada.' }
    return { action: null, text: `Equipamento com calibração até ${formatDate(props.item.next_calibration_date)}.` }
  }

  const replenish = hasPermission('add_iorders') ? 'order' : 'need'
  if (stock.value.status !== 'in_stock' && openOrders.value.length) {
    return { action: null, text: `Existências a repor. Já ${openOrders.value.length === 1 ? 'há um pedido' : `há ${openOrders.value.length} pedidos`} em curso, com ${withUnit(ordered.value, unitCode.value)}.` }
  }
  if (expiryFacts.value.expired) return { action: replenish, text: 'Fora de validade: não use em ensaios. Peça a reposição.' }
  if (!props.inventory.length || stock.value.status === 'out_of_stock') return { action: replenish, text: 'Sem existências em pelo menos um armazém. Peça a reposição.' }
  if (stock.value.status !== 'in_stock') {
    const lasts = stockLasts(props.forecast?.days_left)
    return { action: replenish, text: `No ponto de reposição${lasts ? `: ${lasts}` : ''}.${props.forecast?.suggested_order ? ` Encomende ${withUnit(props.forecast.suggested_order, unitCode.value)}.` : ''}` }
  }
  if (hasPermission('add_reagent_consumption') && props.isReagent) return { action: 'consume', text: 'Registe cada consumo para manter o saldo e a rastreabilidade do lote.' }
  return props.canAdjust ? { action: 'adjust', text: 'Existências acima do ponto de reposição.' } : { action: null, text: 'Existências acima do ponto de reposição.' }
})

const { processing: documentProcessing, message: documentMessage, failed: documentFailed, submit: submitDocumentArchive } = useRecordArchive({
  destroyUrl: ids => route('vap-inventory.items.attachments.delete', { model_id: props.item.id, id: ids[0] }),
  restoreUrl: ids => route('vap-inventory.items.attachments.restore', { model_id: props.item.id, id: ids[0] }),
});

const readableFileSize = (size) => {
    const units = ['Bytes', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
    let i = 0;
    while (size >= 1024 && i < units.length - 1) {
      size /= 1024;
      i++;
    }
    return `${size.toFixed(2)} ${units[i]}`;
  };

function deleteAttachment(model_id, id) {
  if (!props.canEdit || model_id !== props.item.id) return;
  submitDocumentArchive('delete', [id]);
}

function restoreAttachment(id) {
  if (!props.canEdit) return;
  submitDocumentArchive('restore', [id]);
}

function downloadAttachment(file) {
    window.location.assign(route('vap-inventory.items.attachments.download-single', { model_id: file.id }));
}
</script>
