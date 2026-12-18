<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Archive, ChevronDown, History, Pencil, Search } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import SlideOver from '@/Components/slide-over.vue'
import { usePermission } from '@/Composables/usePermissions'
import { useConfirmation } from '@/Composables/useConfirmation'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatQuantity, laboratoryDate, laboratoryInstant, laboratoryTimeZone } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })
const props = defineProps({ conditions: Object, filters: Object, stats: Object, contextLabId: Number, canSign: Boolean })
const { hasPermission } = usePermission()
const { decision, confirm: ask } = useConfirmation()
const canAdd = computed(() => props.canSign && hasPermission('add_temperatures'))
const canEdit = computed(() => props.canSign && hasPermission("edit_temperatures"))
const canArchive = computed(() => props.canSign && hasPermission('delete_temperatures'))

const states = {
  critical: { label: 'Fora dos limites', color: 'var(--pl-bad)' },
  pending: { label: 'Sem avaliação completa', color: 'var(--pl-muted)' },
  within_limits: { label: 'Dentro dos limites', color: 'var(--pl-ok)' },
}
const measurementFields = [
  { key: 'temperature_c', label: 'Temperatura', unit: '°C' },
  { key: 'humidity_percent', label: 'Humidade', unit: '%' },
  { key: 'pressure_kpa', label: 'Pressão', unit: 'kPa' },
  { key: 'co2_ppm', label: 'CO₂', unit: 'ppm' },
]
const limitFields = [
  { key: 'temperature_min_c', label: 'Temp. mínima', unit: '°C' },
  { key: 'temperature_max_c', label: 'Temp. máxima', unit: '°C' },
  { key: 'humidity_min_percent', label: 'Humidade mín.', unit: '%' },
  { key: 'humidity_max_percent', label: 'Humidade máx.', unit: '%' },
]
const numbers = [...measurementFields, ...limitFields]
const fieldNames = {
  area: 'Área', location: 'Localização', recorded_at: 'Data e hora', notes: 'Observações', status: 'Avaliação',
  ...Object.fromEntries(numbers.map(item => [item.key, `${item.label} (${item.unit})`])),
}
const events = { archived: 'Leitura arquivada', created: 'Leitura registada', updated: 'Leitura corrigida' }
const stamp = new Intl.DateTimeFormat('pt-AO', { timeZone: laboratoryTimeZone, dateStyle: 'medium', timeStyle: 'medium' })
function display(key, value) {
  if (value == null || value === '') return '—'
  if (key === 'status') return states[value]?.label ?? 'Por avaliar'
  if (key === 'recorded_at') return stamp.format(laboratoryInstant(value))
  return numbers.some(field => field.key === key) ? formatQuantity(value) : value
}

const status = ref(props.filters.status ?? '')
const search = ref(props.filters.search ?? '')
const editing = ref(null)
const timeline = ref(null)
const archiving = ref(null)
const showRegister = ref(!canAdd.value || !!status.value || !!search.value)
const limits = ref(null)
const area = ref(null)
const editor = ref(null)
const archive = useForm({ reason: '', revision: '', context_lab_id: props.contextLabId })

function reading(record) {
  return {
    area: record?.area ?? '', location: record?.location ?? '', notes: record?.notes ?? '',
    recorded_at: laboratoryDate(record?.recorded_at ?? new Date(), true),
    ...Object.fromEntries(numbers.map(({ key }) => [key, record?.[key]?.replace('.', ',') ?? ''])),
    revision: record?.revision, reason: '', context_lab_id: props.contextLabId,
  }
}
const form = useForm(reading())

async function selectReading(record, focus = true) {
  if (form.isDirty && focus && !await ask({
    title: 'Descartar as alterações?', description: 'Os dados que ainda não guardou nesta leitura serão perdidos.',
    confirm: 'Descartar', cancel: 'Continuar a editar',
  })) return
  editing.value = record
  form.defaults(reading(record))
  form.reset()
  form.clearErrors()
  showRegister.value = !focus || (!record && !canAdd.value)
  await nextTick()
  if (limits.value) limits.value.open = limitFields.some(({ key }) => !!form[key])
  if (focus) area.value?.focus()
}

function submit() {
  if (form.processing) return
  const options = {
    preserveScroll: true,
    onSuccess: () => {
      status.value = ''
      search.value = ''
      selectReading(null, false)
    },
    onError: async errors => {
      if (limitFields.some(({ key }) => errors[key])) limits.value.open = true
      await nextTick()
      editor.value?.querySelector('[aria-invalid="true"], [role="alert"]')?.focus()
    },
  }
  if (editing.value) form.put(route('environmental-conditions.update', editing.value.id), options)
  else form.post(route('environmental-conditions.store'), options)
}

function filter(value = status.value) {
  status.value = value
  showRegister.value = true
  router.get(route('environmental-conditions.index'), {
    search: search.value.trim() || undefined, status: value || undefined,
  }, { preserveState: true, preserveScroll: true, replace: true })
}

function askArchive(record) {
  archive.clearErrors()
  archive.reason = ''
  archive.revision = record.revision
  archive.context_lab_id = props.contextLabId
  archiving.value = record
}
function archiveReading() {
  archive.delete(route('environmental-conditions.destroy', archiving.value.id), {
    preserveScroll: true,
    onSuccess: () => {
      status.value = ''
      search.value = ''
      archiving.value = null
    },
  })
}

watch(() => props.contextLabId, () => {
  archiving.value = timeline.value = null
  selectReading(null, false)
})
</script>

<template>
  <div class="pl-page space-y-5">
    <Head title="Condições ambientais" />
    <PageHeader title="Condições ambientais" lede="Registe medições por área e consulte as leituras que exigem revisão.">
      <template #actions>
        <Link :href="route('temperatures.index')" class="ds-button ds-button-secondary">Catálogo de temperaturas</Link>
      </template>
    </PageHeader>

    <div class="grid grid-cols-2 border-l border-t border-[var(--pl-line)] md:grid-cols-4" role="group" aria-label="Filtrar leituras activas">
      <button v-for="(item, key) in { total: { label: 'Leituras activas', color: 'var(--pl-fg)' }, ...states }" :key="key"
        type="button" class="flex flex-wrap items-baseline justify-between gap-1 border-b border-r border-[var(--pl-line)] p-3 text-left hover:bg-[var(--pl-layer)] aria-pressed:bg-[var(--pl-layer)] sm:px-4"
        :aria-pressed="(status || 'total') === key" @click="filter(key === 'total' ? '' : key)">
        <span class="text-sm" :class="{ 'font-semibold underline underline-offset-4': (status || 'total') === key }">{{ key === 'pending' ? 'Por avaliar' : item.label }}</span>
        <strong class="text-xl tabular-nums" :style="{ color: item.color }">{{ formatQuantity(stats[key]) }}</strong>
      </button>
    </div>

    <div v-if="canAdd || editing" class="flex gap-2 xl:hidden" role="group" aria-label="Vista do registo">
      <button type="button" class="ds-button flex-1" :class="showRegister ? 'ds-button-primary' : 'ds-button-secondary'"
        :aria-pressed="showRegister" @click="showRegister = true">Histórico</button>
      <button type="button" class="ds-button flex-1" :class="showRegister ? 'ds-button-secondary' : 'ds-button-primary'"
        :aria-pressed="!showRegister" @click="showRegister = false">{{ editing ? 'Correcção' : 'Nova leitura' }}{{ form.isDirty ? ' •' : '' }}</button>
    </div>

    <div class="grid items-start gap-5" :class="{ 'xl:grid-cols-[26rem_1fr]': canAdd || editing }">
      <form v-if="canAdd || editing" ref="editor" class="ds-panel overflow-hidden" :class="{ 'hidden xl:block': showRegister }" @submit.prevent="submit">
        <div class="flex items-center justify-between gap-3 border-b border-[var(--pl-line)] px-4 py-3">
          <h2 class="font-semibold">{{ editing ? 'Corrigir leitura' : 'Nova leitura' }}</h2>
          <button v-if="form.isDirty || editing" type="button" class="ds-button ds-button-quiet" :disabled="form.processing"
            @click="selectReading(null)">{{ editing ? 'Cancelar' : 'Limpar' }}</button>
          <span v-else class="text-sm text-[var(--pl-muted)]">Hoje · {{ formatQuantity(stats.today) }}</span>
        </div>
        <fieldset class="min-w-0 space-y-4 p-4" :disabled="form.processing">
          <div class="grid grid-cols-2 gap-3">
            <BaseInput id="condition_area" ref="area" v-model="form.area" label="Área" required maxlength="255" :error="form.errors.area" />
            <BaseInput v-model="form.location" label="Localização" maxlength="255" :error="form.errors.location" />
          </div>
          <DateTimePicker id="recorded_at" v-model="form.recorded_at" type="datetime-local" label="Data e hora de Luanda" :error="form.errors.recorded_at" required />
          <fieldset class="min-w-0">
            <legend class="text-sm font-semibold">Medições</legend>
            <p class="mt-1 text-sm text-[var(--pl-muted)]">Preencha pelo menos uma medição, com até duas casas decimais.</p>
            <div class="mt-3 grid grid-cols-2 gap-3">
              <BaseInput v-for="field in measurementFields" :id="field.key" :key="field.key" v-model="form[field.key]"
                inputmode="decimal" :label="fieldNames[field.key]" :error="form.errors[field.key]" />
            </div>
          </fieldset>
          <details ref="limits" class="group border-y border-[var(--pl-line)]">
            <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 text-sm font-medium">
              Limites de controlo <ChevronDown class="size-4 group-open:rotate-180" aria-hidden="true" />
            </summary>
            <p class="text-sm text-[var(--pl-muted)]">A avaliação compara a temperatura e a humidade com os limites indicados. A pressão e o CO₂ ficam apenas registados.</p>
            <div class="my-4 grid grid-cols-2 gap-3">
              <BaseInput v-for="field in limitFields" :key="field.key" v-model="form[field.key]" :label="fieldNames[field.key]"
                inputmode="decimal" :error="form.errors[field.key]" />
            </div>
          </details>
          <BaseTextarea v-model="form.notes" label="Observações" maxlength="5000" :rows="2" :error="form.errors.notes" />
          <BaseTextarea v-if="editing" v-model="form.reason" label="Motivo da correcção" required maxlength="1000" :error="form.errors.reason" />
          <p v-if="form.errors.history || form.errors.revision || form.errors.context_lab_id" tabindex="-1" role="alert" class="ds-field-error">
            {{ form.errors.history || form.errors.revision || form.errors.context_lab_id }}
          </p>
          <button type="submit" class="ds-button ds-button-primary w-full" :disabled="form.processing">
            {{ form.processing ? 'A guardar…' : editing ? 'Guardar correcção' : 'Registar leitura' }}
          </button>
        </fieldset>
      </form>

      <section class="ds-panel min-w-0" :class="{ 'hidden xl:block': !showRegister && (canAdd || editing) }" aria-labelledby="readings-title">
        <h2 id="readings-title" class="px-4 pt-4 font-semibold">Histórico de leituras</h2>
        <form class="flex flex-wrap items-end gap-3 border-b border-[var(--pl-line)] p-4" role="search" @submit.prevent="filter()">
          <div class="min-w-0 grow basis-full sm:basis-44">
            <BaseInput v-model="search" type="search" maxlength="255" label="Área, localização ou nota" />
          </div>
          <div class="min-w-0 grow">
            <BaseSelect class="ds-field" label="Estado" :model-value="status" @update:model-value="filter">
              <option value="">Todas as activas</option>
              <option v-for="(item, key) in states" :key="key" :value="key">{{ item.label }}</option>
              <option value="archived">Arquivadas</option>
            </BaseSelect>
          </div>
          <button type="submit" class="ds-button ds-button-secondary grow sm:grow-0"><Search aria-hidden="true" /> Pesquisar</button>
        </form>
        <div v-if="!conditions.data.length" class="space-y-2 p-6 text-center">
          <History class="mx-auto size-6 text-[var(--pl-muted)]" aria-hidden="true" />
          <h3 class="font-semibold">{{ filters.search || filters.status ? 'Sem leituras para estes filtros' : 'Ainda não há leituras' }}</h3>
          <button v-if="filters.search || filters.status" class="ds-button ds-button-secondary" type="button" @click="search = ''; filter('')">Limpar filtros</button>
          <p v-else-if="canAdd" class="text-sm text-[var(--pl-muted)]">Após o registo, consulte aqui as medições e as correcções de cada área.</p>
        </div>
        <ol class="divide-y divide-[var(--pl-line)]">
          <li v-for="row in conditions.data" :key="row.id" class="space-y-3 p-4">
            <div class="flex flex-wrap justify-between gap-2 text-sm">
              <div class="min-w-0">
                <h3 class="break-words text-base font-semibold">{{ row.area }}</h3>
                <p class="break-words text-[var(--pl-muted)]">{{ [row.location, display('recorded_at', row.recorded_at), row.recorded_by].filter(Boolean).join(' · ') }}</p>
              </div>
              <strong :style="{ color: states[row.status]?.color }">{{ row.deleted_at ? 'Arquivada' : display('status', row.status) }}</strong>
            </div>
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
              <div v-for="field in measurementFields" :key="field.key">
                <dt class="text-[var(--pl-muted)]">{{ field.label }}</dt>
                <dd class="font-medium tabular-nums">{{ row[field.key] == null ? '—' : formatQuantity(row[field.key]) + ' ' + field.unit }}</dd>
              </div>
            </dl>
            <div class="flex flex-wrap gap-2">
              <button type="button" class="ds-button ds-button-secondary" @click="timeline = row"><History aria-hidden="true" /> Ver registo</button>
              <button v-if="canEdit && !row.deleted_at" type="button" :disabled="form.processing" class="ds-button ds-button-quiet"
                @click="selectReading(row)"><Pencil aria-hidden="true" /> Corrigir</button>
              <button v-if="canArchive && !row.deleted_at && editing?.id !== row.id" type="button" class="ds-button ds-button-quiet"
                @click="askArchive(row)"><Archive aria-hidden="true" /> Arquivar</button>
            </div>
          </li>
        </ol>
        <Pagination v-if="conditions.total" :current_page="conditions.current_page" :last_page="conditions.last_page"
          :from="conditions.from" :to="conditions.to" :total="conditions.total" preserve-state />
      </section>
    </div>

    <SlideOver v-if="timeline" :title="timeline.area" :description="display('recorded_at', timeline.recorded_at)" size="narrow" @closed="timeline = null">
      <template #content>
        <div class="space-y-5 break-words p-5">
          <p class="font-semibold">{{ display('status', timeline.status) }}</p>
          <dl class="divide-y divide-[var(--pl-line)] text-sm">
            <template v-for="(label, key) in fieldNames" :key="key">
              <div v-if="timeline[key] != null && !['area', 'status', 'recorded_at'].includes(key)" class="flex flex-wrap justify-between gap-1 py-2">
                <dt class="text-[var(--pl-muted)]">{{ label }}</dt>
                <dd class="min-w-0 whitespace-pre-line">{{ display(key, timeline[key]) }}</dd>
              </div>
            </template>
          </dl>
          <h3 class="font-semibold">Histórico de alterações</h3>
          <p v-if="!timeline.history.length" class="text-sm">Sem histórico disponível.</p>
          <ol class="space-y-5">
            <li v-for="change in timeline.history" :key="change.id" class="space-y-1 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
              <strong>{{ events[change.event] }}</strong>
              <p class="text-[var(--pl-muted)]">{{ display('recorded_at', change.at) }} · {{ change.by ?? 'Sem nome disponível' }}</p>
              <p v-if="change.reason" class="whitespace-pre-line">{{ change.reason }}</p>
              <p v-for="([before, after], key) in change.changes" :key="key">
                <span class="font-medium">{{ fieldNames[key] }}</span> · {{ display(key, before) }} → {{ display(key, after) }}
              </p>
            </li>
          </ol>
        </div>
      </template>
    </SlideOver>

    <ConfirmDialog v-if="archiving" title="Arquivar leitura?" confirm="Arquivar" variant="warning"
      :description="archiving.area + ' · ' + display('recorded_at', archiving.recorded_at)"
      keep-open-on-confirm :disabled="archive.processing" @confirmed="archiveReading" @canceled="archiving = null">
      <BaseTextarea v-model="archive.reason" label="Motivo do arquivo" hint="A leitura e o histórico continuarão disponíveis em Arquivadas."
        required maxlength="1000" :error="archive.errors.reason" />
      <p v-if="archive.hasErrors && !archive.errors.reason" role="alert" class="ds-field-error">{{ Object.values(archive.errors)[0] }}</p>
    </ConfirmDialog>
    <ConfirmDialog v-if="decision" v-bind="decision" />
  </div>
</template>
