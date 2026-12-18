<script setup>
import { computed, nextTick, ref } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { DialogTitle } from '@headlessui/vue'
import { Archive, ChevronDown, Pencil, Plus, Search } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import Modal from '@/Components/modal.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { sampleDate } from '@/Utils/samplePresentation'

defineOptions({ layout: Layout })

const props = defineProps({
  entries: Array, sources: Array, sourceTypes: Object, today: String, canManage: Boolean,
  users: Array, departments: Array, inventoryItems: Array, parameters: Array,
})
const page = usePage()
const lab = computed(() => page.props.laboratory.active_lab)
const assignments = Boolean(props.entries)
const title = assignments ? 'Matriz de responsabilidades' : 'Registo de fontes de incerteza'
const register = assignments ? 'responsibility-matrix' : 'uncertainty-sources'
const addLabel = assignments ? 'Nova responsabilidade' : 'Nova fonte'
const filter = ref('all')
const search = ref('')
const states = { all: 'Todos os estados', live: 'Em vigor', ...(assignments ? { scheduled: 'Agendado', expired: 'Expirado' } : {}), inactive: 'Inactivo' }
const options = map => Object.entries(map).map(([value, label]) => ({ value, label }))
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const rows = computed(() => (props.entries ?? props.sources).map(record => {
  const name = record.activity ?? record.title
  const area = record.process_area ?? props.sourceTypes?.[record.source_type] ?? record.source_type
  const state = !record.is_active ? 'inactive'
    : record.effective_from > props.today ? 'scheduled'
    : record.effective_until && record.effective_until < props.today ? 'expired' : 'live'
  const fields = assignments ? {
    Responsável: record.responsible_user?.name, Aprovador: record.accountable_user?.name,
    Início: record.effective_from ? sampleDate(record.effective_from) : 'Sem data inicial',
    Fim: record.effective_until ? sampleDate(record.effective_until) : 'Sem data final',
    Consultados: record.consulted_roles, Informados: record.informed_roles, Evidência: record.evidence_requirement,
  } : {
    Parâmetro: record.parameter?.name, Item: record.inventory_item?.name, Descrição: record.description,
    'Método de estimação': record.estimation_method, 'Estratégia de controlo': record.control_strategy,
  }
  const index = fold([name, area, record.department?.name, record.parameter?.code, record.inventory_item?.code, ...Object.values(fields)].join(' '))
  return { record, name, area, state, fields, index }
}))
const liveCount = computed(() => rows.value.filter(row => row.state === 'live').length)
const matches = computed(() => {
  const query = fold(search.value.trim())
  return rows.value.filter(row => (filter.value === 'all' || row.state === filter.value) && row.index.includes(query))
})

const editing = ref(false)
const discard = ref(false)
const keepEditing = ref(null)
const cancel = ref(null)
let lastControl
let editingLab
const selected = ref(null)
const feedback = ref(null)
const archive = useForm({})
const blank = {
  department_id: null, is_active: true,
  ...(assignments ? {
    process_area: '', activity: '', responsible_user_id: null, accountable_user_id: null,
    consulted_roles: '', informed_roles: '', evidence_requirement: '', effective_from: '', effective_until: '',
  } : {
    title: '', source_type: '', parameter_id: null, inventory_item_id: null,
    description: '', estimation_method: '', control_strategy: '',
  }),
}
const form = useForm(blank)
const relations = computed(() => [
  ['department_id', 'Departamento', props.departments],
  ...assignments ? [['responsible_user_id', 'Responsável', props.users], ['accountable_user_id', 'Aprovador', props.users]]
    : [['parameter_id', 'Parâmetro', props.parameters], ['inventory_item_id', 'Equipamento ou item', props.inventoryItems]],
].map(([key, label, items]) => {
  const choices = (items ?? []).map(item => ({ label: item.code ? item.code + ' · ' + item.name : item.name, value: item.id }))
  return { key, label, choices }
}))
function edit(record = null) {
  const initial = { ...blank }
  for (const key in initial) initial[key] = record?.[key] ?? initial[key]
  selected.value = record
  editingLab = lab.value.id
  discard.value = false
  form.defaults(initial)
  form.resetAndClearErrors()
  editing.value = true
}
function close() {
  if (form.processing) return
  if (!form.isDirty) {
    editing.value = false
    return
  }
  if (!discard.value) lastControl = document.activeElement
  discard.value = !discard.value
  nextTick(() => {
    if (discard.value) keepEditing.value?.focus()
    else (lastControl?.isConnected && lastControl !== document.body ? lastControl : cancel.value)?.focus()
  })
}
function save() {
  if (form.processing || discard.value) return
  const record = selected.value
  form.transform(data => ({ ...data, context_lab_id: editingLab, ...(record && { revision: record.revision }) }))
    .submit(record ? 'put' : 'post', record ? route(register + '.update', record.id) : route(register + '.store'), {
      preserveScroll: true,
      onError: () => nextTick(() => feedback.value?.focus()),
      onSuccess: () => { editing.value = false },
    })
}
const archiving = ref(null)
function confirmArchive() {
  if (archive.processing) return
  const { record } = archiving.value
  archive.transform(() => ({ context_lab_id: record.lab_id, revision: record.revision }))
    .delete(route(register + '.destroy', record.id), {
      preserveScroll: true,
      onSuccess: () => { archiving.value = null },
    })
}
</script>

<template>
  <div class="pl-page space-y-5">
    <PageHeader :title="title" :lede="assignments
      ? 'Quem executa e aprova cada actividade, quem é consultado e que evidência conservar.'
      : 'Identifique o que afecta a medição e registe como estimar e controlar cada contribuição.'">
      <template #actions>
        <button v-if="canManage" class="ds-button ds-button-primary" @click="edit()">
          <Plus aria-hidden="true" class="size-4" />{{ addLabel }}
        </button>
        <span v-else class="ds-badge">Só de leitura</span>
      </template>
    </PageHeader>

    <section class="ds-card">
      <header class="flex flex-wrap items-baseline justify-between gap-2 p-4 sm:px-6">
        <h2 class="min-w-0 text-base font-semibold wrap-anywhere">{{ lab.name }}</h2>
        <p class="text-sm text-[var(--pl-muted)]"><strong class="text-[var(--pl-ok)]">{{ liveCount }} em vigor</strong> · {{ rows.length }} no total</p>
      </header>
      <div v-if="rows.length" class="grid gap-3 px-4 pb-4 sm:grid-cols-[1fr_15rem] sm:px-6">
        <BaseInput v-model="search" type="search" aria-label="Pesquisar no registo" :placeholder="assignments ? 'Actividade, pessoa ou departamento' : 'Fonte, parâmetro ou equipamento'">
          <template #leading><Search class="size-4" aria-hidden="true" /></template>
        </BaseInput>
        <BaseSelect v-model="filter" aria-label="Filtrar por estado" :options="options(states)" />
        <p class="sr-only" role="status">{{ matches.length }} resultados</p>
      </div>

      <article v-for="row in matches" :key="row.record.id" class="flex flex-col gap-3 border-t border-[var(--pl-line)] p-4 sm:flex-row sm:items-start sm:px-6">
        <details class="group min-w-0 flex-1 wrap-anywhere">
          <summary class="flex cursor-pointer list-none items-start gap-3">
            <ChevronDown class="mt-1 size-4 shrink-0 group-open:rotate-180" aria-hidden="true" />
            <span class="min-w-0">
              <span class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <strong class="font-semibold">{{ row.name }}</strong>
                <span class="ds-badge" :class="{ 'ds-badge-success': row.state === 'live', 'ds-badge-danger': row.state === 'expired' }">{{ states[row.state] }}</span>
              </span>
              <span class="mt-1 block text-sm text-[var(--pl-muted)]">{{ [row.area, row.record.department?.name, row.record.responsible_user?.name ?? row.record.parameter?.name].filter(Boolean).join(' · ') }}</span>
            </span>
          </summary>
          <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2 sm:pl-8">
            <div v-for="(value, label) in row.fields" :key="label">
              <dt class="text-[var(--pl-muted)]">{{ label }}</dt>
              <dd class="mt-1 whitespace-pre-line">{{ value || 'Não registado' }}</dd>
            </div>
          </dl>
        </details>
        <div v-if="canManage" class="flex flex-wrap gap-2">
          <button type="button" class="ds-button ds-button-secondary" :aria-label="'Editar ' + row.name" @click="edit(row.record)"><Pencil aria-hidden="true" class="size-4" />Editar</button>
          <button type="button" class="ds-button ds-button-ghost" :aria-label="'Arquivar ' + row.name" @click="archive.clearErrors(); archiving = row"><Archive aria-hidden="true" class="size-4" />Arquivar</button>
        </div>
      </article>
      <div v-if="!matches.length" class="grid justify-items-start gap-2 border-t border-[var(--pl-line)] p-6">
        <template v-if="rows.length">
          <p>Sem resultados para esta pesquisa.</p>
          <button class="ds-button ds-button-secondary" @click="search = ''; filter = 'all'">Limpar filtros</button>
        </template>
        <template v-else>
          <p class="font-semibold">{{ assignments ? 'Ainda não há responsabilidades definidas.' : 'Ainda não há fontes de incerteza registadas.' }}</p>
          <p v-if="canManage" class="text-sm text-[var(--pl-muted)]">{{ assignments
            ? 'Comece por uma actividade, como a revisão de resultados. Indique o responsável e o aprovador.'
            : 'Comece por um método em uso. Associe o parâmetro ou instrumento e documente a forma de controlo.' }}</p>
        </template>
      </div>
    </section>

    <Modal v-if="canManage" :show="editing" :closeable="!form.processing" @close="close">
      <form class="flex max-h-[calc(100dvh-4rem)] flex-col" @submit.prevent="save">
        <header class="border-b border-[var(--pl-line)] px-5 py-4">
          <DialogTitle as="h2" class="pl-d3">{{ selected ? (assignments ? 'Editar responsabilidade' : 'Editar fonte') : addLabel }}</DialogTitle>
          <p class="mt-1 text-sm wrap-anywhere text-[var(--pl-muted)]">{{ lab.name }}</p>
        </header>
        <div :inert="discard" class="grid min-h-0 gap-4 overflow-y-auto overscroll-contain p-5">
          <div v-if="form.hasErrors" ref="feedback" tabindex="-1" role="alert" class="text-sm text-[var(--pl-bad)]">
            <p v-for="(message, field) in form.errors" :key="field">{{ message }}</p>
          </div>
          <div class="grid min-w-0 gap-4 sm:grid-cols-2">
            <template v-if="assignments">
              <BaseInput v-model="form.activity" label="Actividade" :error="form.errors.activity" required maxlength="255" />
              <BaseInput v-model="form.process_area" label="Área de processo" :error="form.errors.process_area" required maxlength="255" />
            </template>
            <template v-else>
              <BaseInput v-model="form.title" label="Nome da fonte" :error="form.errors.title" required maxlength="255" />
              <BaseSelect v-model="form.source_type" label="Tipo de fonte" placeholder="Seleccionar tipo" :options="options(sourceTypes)" :error="form.errors.source_type" required />
            </template>
            <div v-for="field in relations" :key="field.key" class="min-w-0" :class="{ 'col-span-full': field.key === 'department_id' }">
              <Combobox :title-label="field.label" :placeholder="'Seleccionar ' + field.label.toLowerCase()" :has-error="form.errors[field.key]"
                :options="field.choices" :model-value="field.choices.find(item => item.value === form[field.key]) ?? null"
                @update:model-value="form[field.key] = $event?.value ?? null" />
              <div v-if="form[field.key] && !field.choices.some(item => item.value === form[field.key])" class="ds-field-error">
                Associação indisponível. Seleccione outra opção ou
                <button type="button" class="underline" @click="form[field.key] = null">remova a associação</button>.
              </div>
            </div>
            <template v-if="assignments">
              <BaseInput v-model="form.effective_from" label="Em vigor desde" type="date" :error="form.errors.effective_from" />
              <BaseInput v-model="form.effective_until" label="Em vigor até" type="date" :min="form.effective_from" :error="form.errors.effective_until" />
              <BaseInput v-model="form.consulted_roles" label="Funções consultadas" maxlength="255" :error="form.errors.consulted_roles" />
              <BaseInput v-model="form.informed_roles" label="Funções informadas" maxlength="255" :error="form.errors.informed_roles" />
            </template>
          </div>
          <BaseTextarea v-if="assignments" v-model="form.evidence_requirement" label="Evidência a conservar" :rows="2" maxlength="5000" :error="form.errors.evidence_requirement" />
          <template v-else>
            <BaseTextarea v-model="form.description" label="Descrição" :rows="2" maxlength="5000" :error="form.errors.description" />
            <BaseTextarea v-model="form.estimation_method" label="Método de estimação" :rows="2" maxlength="5000" :error="form.errors.estimation_method" />
            <BaseTextarea v-model="form.control_strategy" label="Estratégia de controlo" :rows="2" maxlength="5000" :error="form.errors.control_strategy" />
          </template>
          <label class="inline-flex items-center gap-3 text-sm font-semibold">
            <CheckboxInput v-model="form.is_active" class="ds-checkbox" />
            {{ assignments ? 'Responsabilidade activa no período indicado' : 'Fonte activa' }}
          </label>
        </div>
        <footer class="flex flex-wrap items-center justify-end gap-2 border-t border-[var(--pl-line)] p-4">
          <template v-if="discard">
            <strong id="discard-question" role="alert" class="mr-auto w-full text-sm sm:w-auto">Descartar alterações?</strong>
            <button ref="keepEditing" type="button" aria-describedby="discard-question" class="ds-button ds-button-secondary" @click="close">Continuar a editar</button>
            <button type="button" class="ds-button ds-button-danger" @click="editing = false">Descartar</button>
          </template>
          <template v-else>
            <button ref="cancel" type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="close">Cancelar</button>
            <button class="ds-button ds-button-primary" :disabled="form.processing || (selected && !form.isDirty)">{{ form.processing ? 'A guardar…' : 'Guardar' }}</button>
          </template>
        </footer>
      </form>
    </Modal>
    <ConfirmDialog v-if="archiving" title="Arquivar registo?" :description="'«' + archiving.name + '» sairá do registo. O histórico será conservado.'"
      :confirm="archive.processing ? 'A arquivar…' : 'Arquivar'" :disabled="archive.processing" keep-open-on-confirm
      @confirmed="confirmArchive" @canceled="archiving = null">
      <p v-if="archive.hasErrors" class="ds-field-error" role="alert">{{ Object.values(archive.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>
