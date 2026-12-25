<template>
  <div class="pl-page" data-template="queue">
    <PageHeader :crumbs="crumbs" :title="warehouse ? `Contar ${warehouse.name}` : 'Contagem de existências'" :lede="lede">
      <template v-if="warehouse" #actions>
        <button type="button" class="ds-button ds-button-quiet" :aria-pressed="blind" @click="blind = !blind">{{ blind ? 'Mostrar saldos' : 'Esconder saldos' }}</button>
        <Link :href="route('vap-inventory.count.create')" class="ds-button ds-button-secondary">Mudar de armazém</Link>
      </template>
    </PageHeader>

    <section v-if="!warehouse" class="pl-panel" aria-labelledby="count-warehouses-title">
      <div class="pl-panel-head"><h2 id="count-warehouses-title" class="pl-k">Escolha o armazém</h2></div>
      <template v-for="place in warehouses" :key="place.id">
        <Link v-if="place.positions" :href="route('vap-inventory.count.create', { warehouse: place.id })" class="pl-row min-h-16 hover:bg-[var(--pl-layer)]">
          <span class="min-w-0">
            <span class="block font-medium">{{ place.name }}</span>
            <span class="block text-sm text-[var(--pl-muted)]">{{ place.location || 'Sem localização' }} · {{ counted(place.positions, 'item', 'itens') }}</span>
          </span>
          <span class="flex shrink-0 items-center gap-4">
            <StatusChip :tone="lastCount(place).tone">{{ lastCount(place).text }}</StatusChip>
            <ArrowRight class="size-4" aria-hidden="true" />
          </span>
        </Link>
        <div v-else class="pl-row min-h-16 text-[var(--pl-faint)]"><span>{{ place.name }}</span><span class="text-sm">Sem itens para contar</span></div>
      </template>
      <div v-if="!warehouses.length" class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
        <span class="pl-k">Nenhum armazém activo</span>
        <p class="text-sm text-[var(--pl-muted)]">Crie um armazém antes de contar existências.</p>
      </div>
    </section>

    <template v-else>
      <StateCells v-model="show" :items="cells" label="Filtrar linhas da contagem" />

      <div v-if="restored" class="pl-banner mt-6 flex flex-wrap items-center justify-between gap-3" role="status">
        <p class="text-sm">Recuperámos a contagem que ficou a meio neste dispositivo.</p>
        <button type="button" class="ds-link" @click="restart">Começar de novo</button>
      </div>

      <section class="pl-panel mt-6" :aria-label="`Linhas de ${warehouse.name}`">
        <form class="pl-filter border-x-0 border-t-0" role="search" @submit.prevent="scan">
          <label for="count-search" class="pl-filter-prompt"><ScanBarcode aria-hidden="true" /><span class="sr-only">Procurar ou ler código</span></label>
          <BaseInput id="count-search" v-model="term" type="search" data-bare class="pl-filter-input" autocomplete="off" placeholder="QR, código, nome ou lote" />
        </form>
        <p v-if="scanMessage" class="border-b border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-bad)]" role="alert">{{ scanMessage }}</p>

        <DataTable v-if="visible.length">
          <thead>
            <tr>
              <th scope="col">Item</th>
              <th scope="col">Lote</th>
              <th v-if="!blind" scope="col" class="text-right">Registado</th>
              <th scope="col">Contado</th>
              <th v-if="!blind" scope="col">Diferença</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="line in visible" :key="line.key">
              <td>
                <span class="block font-medium">{{ line.item.name }}</span>
                <span class="block text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ line.item.code || line.item.internal_code || 'Sem código' }}</span><template v-if="line.item.category"> · {{ line.item.category }}</template></span>
              </td>
              <td>
                <Link v-if="line.batch_id && hasPermission('view_inventory')" class="ds-link pl-num" :href="route('vap-inventory.lots.show', line.batch_id)">{{ line.batch }} · #{{ line.batch_id }}</Link>
                <span v-else class="pl-num">{{ line.batch || '—' }}</span>
                <span v-if="line.state === 'held'" class="block text-xs font-medium text-[var(--pl-bad)]">Quarentena</span>
                <span v-if="line.expiry_date" class="block text-xs" :class="daysUntil(line.expiry_date) < 0 ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ daysUntil(line.expiry_date) < 0 ? 'Venceu a' : 'Até' }} {{ formatDate(line.expiry_date) }}</span>
              </td>
              <td v-if="!blind" class="pl-num text-right">{{ withUnit(line.expected, line.unit) }}</td>
              <td>
                <div class="flex items-center gap-2">
                  <BaseInput :id="`count-${line.key}`" v-model="entries[line.key].counted" data-bare class="ds-field pl-num w-28 text-right" type="text" inputmode="decimal" autocomplete="off"
                    :error="lineError(line) || undefined" :aria-label="`Quantidade contada de ${line.item.name}${line.batch ? `, lote ${line.batch}` : ''}`" @keydown.enter.prevent="next(line)" />
                  <span class="text-sm text-[var(--pl-muted)]">{{ line.unit }}</span>
                </div>
                <p v-if="lineError(line)" class="ds-field-error" role="alert">{{ lineError(line) }}</p>
              </td>
              <td v-if="!blind">
                <span v-if="line.difference === null" class="text-[var(--pl-faint)]">Por contar</span>
                <span v-else-if="line.difference === 0" class="inline-flex items-center gap-2 text-[var(--pl-ok)]"><Check class="size-4" aria-hidden="true" /> Certo</span>
                <div v-else-if="line.difference" class="grid gap-2">
                  <span class="pl-num font-medium" :class="line.difference > 0 ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-bad)]'">{{ line.difference > 0 ? '+' : '−' }}{{ withUnit(Math.abs(line.difference), line.unit) }}</span>
                  <BaseInput v-model="entries[line.key].notes" data-bare class="ds-field w-full min-w-40" maxlength="255" placeholder="Porquê? (opcional)" :aria-label="`Motivo da diferença em ${line.item.name}`" />
                </div>
              </td>
            </tr>
          </tbody>
        </DataTable>
        <div v-else class="ds-empty-state m-4 grid justify-items-start gap-2 p-6">
          <span class="pl-k">{{ lines.length ? 'Nenhuma linha neste filtro' : 'Este armazém não tem itens' }}</span>
          <button v-if="lines.length" type="button" class="ds-link" @click="term = ''; show = 'all'">Ver todas as linhas</button>
        </div>
      </section>

      <p v-if="form.errors.lines" class="ds-alert ds-alert-danger mt-6" role="alert">{{ form.errors.lines }}</p>

      <NextStepBar>
        {{ progress }}
        <template #actions>
          <button type="button" class="ds-button ds-button-primary" :disabled="form.processing || !done.length || invalid.length > 0" @click="submit">{{ form.processing ? 'A registar…' : 'Registar contagem' }}</button>
        </template>
      </NextStepBar>
    </template>

    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>

<script setup>
import { usePermission } from '@/Composables/usePermissions'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { ArrowRight, Check, ScanBarcode } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import { countDifference, scannedLine, withUnit } from '@/Support/inventory.mjs'
import { counted, daysUntil, formatDate } from '@/Utils/presentation.mjs'

/**
 * Physical stock count of one warehouse. Only the lines that were counted are sent, so a
 * count can cover part of the shelves. What is typed stays on the device until it is
 * registered: a warehouse is often out of network.
 */
const { hasPermission } = usePermission()
const props = defineProps({
  warehouses: { type: Array, default: () => [] },
  warehouse: { type: Object, default: null },
  /** One line per lot, and one for what is held outside lots. */
  lines: { type: Array, default: () => [] },
})

const { decision, confirm: ask } = useConfirmation()
const form = useForm({ warehouse_id: props.warehouse?.id, lines: [] })

const crumbs = computed(() => [
  { title: 'Inventário' },
  { title: 'Itens', url: route('vap-inventory.items.index') },
  ...(props.warehouse ? [{ title: 'Contagem', url: route('vap-inventory.count.create') }, { title: props.warehouse.name }] : [{ title: 'Contagem' }]),
])
const lede = computed(() => props.warehouse
  ? 'Escreva o que está na prateleira. Só as linhas contadas são registadas, e cada diferença fica no histórico do item.'
  : 'Compare o que está nas prateleiras com o que está registado, um armazém de cada vez.')

function lastCount({ last_counted_at: at }) {
  if (!at) return { tone: 'wait', text: 'Nunca contado' }
  const days = -daysUntil(at)
  return { tone: days > 90 ? 'wait' : 'ok', text: days === 0 ? 'Contado hoje' : `Contado há ${counted(days, 'dia')}` }
}

// --- What is being typed, kept on this device ----------------------------------
const storageKey = `inventory-count:${props.warehouse?.id}`
const saved = read()
const entries = reactive(Object.fromEntries(props.lines.map(line => [line.key, { counted: saved[line.key]?.counted ?? '', notes: saved[line.key]?.notes ?? '' }])))
const restored = ref(props.lines.some(line => entries[line.key].counted !== ''))
const blind = ref(false)

function read() {
  try {
    return (props.warehouse && JSON.parse(window.localStorage.getItem(storageKey))) || {}
  } catch {
    return {}
  }
}
function keep() {
  try {
    const started = Object.entries(entries).filter(([, entry]) => entry.counted !== '')
    if (started.length) window.localStorage.setItem(storageKey, JSON.stringify(Object.fromEntries(started)))
    else window.localStorage.removeItem(storageKey)
  } catch {
    // Private windows may refuse storage; the count still works without a draft.
  }
}
watch(entries, keep, { deep: true })
// A lot received meanwhile brings a line that was not here before.
watch(() => props.lines, lines => lines.forEach((line) => { entries[line.key] ??= { counted: '', notes: '' } }))

function restart() {
  Object.values(entries).forEach(entry => Object.assign(entry, { counted: '', notes: '' }))
  restored.value = false
}

// --- Lines -------------------------------------------------------------------
const term = ref('')
const show = ref('all')
const scanMessage = ref('')
const rows = computed(() => props.lines.map((line) => {
  const entry = entries[line.key] ?? { counted: '', notes: '' }
  return { ...line, difference: countDifference({ counted: entry.counted, expected: line.expected }) }
}))
const invalid = computed(() => rows.value.filter(line => Number.isNaN(line.difference)))
const done = computed(() => rows.value.filter(line => line.difference !== null && !Number.isNaN(line.difference)))
const different = computed(() => done.value.filter(line => line.difference !== 0))

const visible = computed(() => {
  const words = term.value.trim().toLowerCase()
  return rows.value.filter(line => ({ all: true, pending: line.difference === null, done: line.difference !== null, different: Boolean(line.difference) }[show.value]))
    .filter(line => /^batch:\d+$/.test(words) ? 'batch:' + line.batch_id === words : !words || [line.item.name, line.item.code, line.item.internal_code, line.item.barcode, line.batch, line.batch_id && 'BATCH:' + line.batch_id].some(text => String(text ?? '').toLowerCase().includes(words)))
})
const cells = computed(() => [
  { key: 'all', label: 'Todas', value: rows.value.length },
  { key: 'pending', label: 'Por contar', value: rows.value.filter(line => line.difference === null).length },
  { key: 'done', label: 'Contadas', value: done.value.length },
  // A blind count does not tell where the differences are.
  ...(blind.value ? [] : [{ key: 'different', label: 'Com diferença', value: different.value.length, tone: different.value.length ? 'bad' : undefined }]),
])
watch(blind, (hidden) => { if (hidden && show.value === 'different') show.value = 'all' })
watch(term, () => { scanMessage.value = '' })

const focus = async (line) => {
  await nextTick()
  const field = document.getElementById(`count-${line.key}`)
  field?.focus()
  field?.select()
}
/** A reader types the code and presses Enter: go straight to that line's quantity. */
function scan() {
  const line = scannedLine(rows.value, term.value) ?? (visible.value.length === 1 && term.value.trim() ? visible.value[0] : null)
  if (!line) {
    scanMessage.value = visible.value.length ? 'Há várias linhas. Leia a etiqueta QR do lote ou escolha a linha a contar.' : `Nada neste armazém com "${term.value.trim()}".`
    return
  }
  show.value = 'all'
  term.value = ''
  focus(line)
}
function next(line) {
  const following = visible.value[visible.value.findIndex(row => row.key === line.key) + 1]
  if (following) focus(following)
  else document.getElementById('count-search')?.focus()
}

// --- Registering -------------------------------------------------------------
const sent = ref([])
function lineError(line) {
  if (Number.isNaN(line.difference)) return 'Escreva um número, zero ou mais.'
  const index = sent.value.indexOf(line.key)
  return index < 0 ? '' : form.errors[`lines.${index}.counted`] ?? ''
}
const progress = computed(() => {
  if (invalid.value.length) return `${counted(invalid.value.length, 'quantidade por corrigir', 'quantidades por corrigir')}.`
  if (!done.value.length) return 'Ainda não contou nenhuma linha.'
  const differences = blind.value ? '' : different.value.length ? `, ${counted(different.value.length, 'com diferença', 'com diferença')}` : ', sem diferenças'
  return `${done.value.length} de ${counted(rows.value.length, 'linha contada', 'linhas contadas')}${differences}.`
})

async function submit() {
  const changes = different.value.length
  const accepted = await ask({
    title: 'Registar contagem',
    description: changes
      ? `${counted(changes, 'saldo vai ser corrigido', 'saldos vão ser corrigidos')} para a quantidade contada. ${counted(rows.value.length - done.value.length, 'linha por contar fica', 'linhas por contar ficam')} como está registado.`
      : 'As quantidades contadas são iguais às registadas. Nenhum saldo muda.',
    cancel: 'Continuar a contar',
    confirm: 'Registar',
  })
  if (!accepted) return
  sent.value = done.value.map(line => line.key)
  form.transform(() => ({
    warehouse_id: props.warehouse.id,
    lines: done.value.map(line => ({
      inventory_id: line.inventory_id,
      batch_id: line.batch_id,
      expected: line.expected,
      counted: String(entries[line.key].counted).trim().replace(',', '.'),
      notes: line.difference ? entries[line.key].notes || null : null,
    })),
  })).post(route('vap-inventory.count.store'), {
    preserveScroll: true,
    onSuccess: () => window.localStorage.removeItem(storageKey),
    onError: () => {
      const failed = rows.value.find(line => lineError(line))
      if (failed) {
        show.value = 'all'
        term.value = ''
        focus(failed)
      }
    },
  })
}
</script>
