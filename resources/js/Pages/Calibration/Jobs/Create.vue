<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import Combobox from '@/Components/combobox.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import SlideOver from '@/Components/slide-over.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { dueState, formatRange, instrumentFromEquipment, instrumentValues } from '@/Support/calibrationJobs.mjs'
import { counted, daysUntil, formatDate } from '@/Utils/presentation.mjs'
import InstrumentFields from '../partials/InstrumentFields.vue'
import OrderFields from '../partials/OrderFields.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  procedures: { type: Array, default: () => [] },
  technicians: { type: Array, default: () => [] },
  instrument: { type: Object, default: null },
  item: { type: Object, default: null },
  today: { type: String, required: true },
  disciplines: { type: Object, default: () => ({}) },
})

// --- Whose instruments ------------------------------------------------------------
const owner = ref(props.item || (props.instrument && !props.instrument.customer_id) ? 'own' : 'customer')
const customer = ref(props.instrument?.customer_id ? { value: props.instrument.customer_id, label: props.instrument.customer } : null)
const known = ref([])
const loading = ref(false)
const failed = ref(false)
const picked = ref(props.instrument ? [entry(props.instrument)] : [])

function entry(instrument) {
  const usable = props.procedures.filter(procedure => procedure.discipline === instrument.discipline)
  const usual = props.procedures.find(procedure => procedure.id === instrument.calibration_procedure_id)
  return { instrument, calibration_procedure_id: usual?.id ?? (usable.length === 1 ? usable[0].id : null), condition_notes: '' }
}

const search = ref('')
const reload = ref(0)
watch([owner, customer], ([newOwner], [oldOwner]) => {
  if (newOwner !== oldOwner) customer.value = null
  picked.value = []
  search.value = ''
  form.customer_reference = ''
  form.interval_agreed = false
  form.clearErrors()
})

watch([owner, customer, search, reload], ([source, selected, filter], _, onCleanup) => {
  const internal = source === 'own'
  known.value = []
  failed.value = false
  loading.value = internal || Boolean(selected)
  if (!loading.value) return
  const query = new URLSearchParams(internal ? { own: '1' } : { customer: selected.value })
  if (filter.trim()) query.set('q', filter.trim())
  const controller = new AbortController()
  const load = async () => {
    try {
      const response = await fetch(`${route('calibration.instruments.search')}?${query}`, {
        headers: { Accept: 'application/json' }, signal: controller.signal,
      })
      if (!response.ok) throw new Error('lookup failed')
      const instruments = await response.json()
      if (!controller.signal.aborted) known.value = instruments
    } catch {
      if (!controller.signal.aborted) failed.value = true
    } finally {
      if (!controller.signal.aborted) loading.value = false
    }
  }
  const timer = filter ? setTimeout(load, 180) : null
  if (!timer) load()
  onCleanup(() => {
    clearTimeout(timer)
    controller.abort()
  })
}, { immediate: true })

const isPicked = instrument => picked.value.some(item => item.instrument.id === instrument.id)
function toggle(instrument) {
  picked.value = isPicked(instrument) ? picked.value.filter(item => item.instrument.id !== instrument.id) : [...picked.value, entry(instrument)]
}
const listed = computed(() => [
  ...picked.value.map(item => known.value.find(instrument => instrument.id === item.instrument.id) ?? item.instrument),
  ...known.value.filter(instrument => !isPicked(instrument)),
])
const own = computed(() => owner.value === 'own')
const labDaysUntil = date => daysUntil(date, props.today)

async function loadCustomers(query) {
  const response = await fetch(`${route('customers.getCustomer')}?q=${encodeURIComponent(query ?? '')}`, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('customer lookup failed')
  return (await response.json()).map(({ id, name, code }) => ({ value: id, label: code ? `${name} · ${code}` : name }))
}

// --- A new instrument, without leaving the reception ----------------------------------
const registering = ref(Boolean(props.item))
const registration = useForm(instrumentFromEquipment(props.item))
const saving = ref(false)
const registrationError = ref('')
function startRegistration() {
  Object.assign(registration, instrumentValues(own.value ? { interval_months: null } : { customer_id: customer.value?.value }))
  registration.clearErrors()
  registrationError.value = ''
  registering.value = true
}
async function register() {
  if (saving.value) return
  saving.value = true
  registration.clearErrors()
  registrationError.value = ''
  try {
    const response = await fetch(route('calibration.instruments.quick'), {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') },
      body: JSON.stringify({ ...registration.data(), customer_id: owner.value === 'customer' ? customer.value?.value ?? null : null }),
    })
    const body = await response.json()
    if (response.status === 422) { registration.setError(Object.fromEntries(Object.entries(body.errors).map(([key, [message]]) => [key, message]))); return }
    if (!response.ok) throw new Error('registration failed')
    known.value = [...known.value.filter(instrument => instrument.id !== body.id), body]
    toggle(body)
    registering.value = false
  } catch {
    registrationError.value = 'Não foi possível registar o instrumento. Verifique a ligação e tente outra vez.'
  } finally {
    saving.value = false
  }
}

// --- The delivery ------------------------------------------------------------------------
const form = useForm({
  items: [], received_at: props.today, due_at: null, customer_reference: '', technician_id: null, site: 'laboratory', site_address: '', conformity_requested: true, interval_agreed: false,
})
function submit() {
  form.transform(data => ({
    ...data, customer_id: own.value ? null : customer.value?.value, items: picked.value.map(({ instrument, calibration_procedure_id, condition_notes }) => ({ calibration_instrument_id: instrument.id, calibration_procedure_id, condition_notes })),
  })).post(route('calibration.jobs.store'), { preserveScroll: true })
}
const without = computed(() => picked.value.filter(item => !item.calibration_procedure_id).length)
const suitable = instrument => [...props.procedures].sort((a, b) => Number(b.discipline === instrument.discipline) - Number(a.discipline === instrument.discipline))
</script>

<template>
  <div class="pl-page space-y-6" data-template="form">
    <Head title="Receber instrumentos" />
    <PageHeader :trail="[{ title: 'Calibrações', url: route('calibration.jobs.index') }, { title: 'Receber' }]" title="Receber instrumentos" lede="Escolha tudo o que chegou nesta entrega. Cada instrumento fica com a sua ordem." />

    <p v-if="!procedures.length" role="status" class="pl-banner pl-banner-warn text-sm"><span>Nenhum procedimento está em vigor. <Link :href="route('calibration.procedures.index')" class="ds-link">Aprove um procedimento</Link> antes de receber instrumentos.</span></p>
    <p v-if="form.hasErrors" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.items || 'Reveja os campos assinalados. Nada foi guardado.' }}</p>

    <form :aria-busy="form.processing" @submit.prevent="submit">
      <section class="pl-form-section">
        <header><h2 class="pl-d3">O que chegou</h2><p>Os instrumentos já conhecidos aparecem com a data da última calibração.</p></header>
        <div class="grid gap-6">
          <div class="pl-choices">
            <label class="pl-choice"><RadioInput v-model="owner" name="owner" value="customer" /><span><strong>De um cliente</strong><small>Calibração prestada como serviço.</small></span></label>
            <label class="pl-choice"><RadioInput v-model="owner" name="owner" value="own" /><span><strong>Do laboratório</strong><small>Calibração interna de equipamento próprio.</small></span></label>
          </div>
          <Combobox v-if="owner === 'customer'" v-model="customer" title-label="Cliente" :load-options="loadCustomers" placeholder="Nome ou código" />

          <p v-if="picked.some(entry => entry.instrument.inventory_item_id)" class="pl-banner pl-banner-warn text-sm">Ao registar a recepção, os equipamentos ligados ao inventário ficam indisponíveis até à verificação e autorização de uso.</p>
          <div v-if="owner === 'own' || customer" class="pl-panel">
            <div class="pl-panel-head flex-wrap"><h3 class="font-semibold">Instrumentos</h3><button type="button" class="ds-button ds-button-secondary" @click="startRegistration"><Plus aria-hidden="true" /> Registar outro</button></div>
            <div v-if="search || known.length > 10" class="px-4 pt-4">
              <BaseInput v-model="search" type="search" label="Procurar instrumento" placeholder="Nome, código ou série" maxlength="120" />
            </div>
            <p v-if="loading" role="status" class="p-4 text-sm text-[var(--pl-muted)]">A procurar…</p>
            <p v-else-if="failed" role="alert" class="p-4 text-sm">Não foi possível ler os instrumentos. <button type="button" class="ds-link" @click="reload++">Tentar outra vez</button></p>
            <p v-else-if="search && !known.length" role="status" class="p-4 text-sm pl-muted">Nenhuma correspondência. Os instrumentos escolhidos continuam na ordem.</p>
            <p v-else-if="!listed.length" class="p-4 text-sm text-[var(--pl-muted)]">{{ owner === 'own' ? 'Ainda não há equipamento próprio registado para calibrar.' : 'Este cliente ainda não tem instrumentos registados.' }}</p>
            <ul v-if="listed.length" class="divide-y divide-[var(--pl-line)]">
              <li v-for="instrument in listed" :key="instrument.id" class="grid gap-4 p-4">
                <label class="flex flex-wrap items-start gap-3 text-sm">
                  <CheckboxInput class="mt-1" :checked="isPicked(instrument)" @change="toggle(instrument)" />
                  <span class="min-w-32 flex-1 wrap-anywhere">
                    <strong class="block font-semibold">{{ instrument.name }}</strong>
                    <span class="text-[var(--pl-muted)]">{{ [instrument.code, instrument.make, instrument.serial_number && `N.º ${instrument.serial_number}`, instrument.customer_tag, formatRange(instrument)].filter(Boolean).join(' · ') }}</span>
                    <span v-if="instrument.open_jobs" class="block font-medium text-[var(--pl-bad)]">Já tem uma ordem por acabar.</span>
                  </span>
                  <span class="shrink-0 text-right text-xs text-[var(--pl-muted)]">{{ instrument.last_calibrated_at ? `Calibrado a ${formatDate(instrument.last_calibrated_at)}` : 'Nunca calibrado aqui' }}<span v-if="instrument.next_calibration_at" class="block" :class="{ 'font-medium text-[var(--pl-bad)]': labDaysUntil(instrument.next_calibration_at) < 0 }">{{ dueState(instrument.next_calibration_at, labDaysUntil, formatDate).label }}</span></span>
                </label>
                <div v-for="(item, index) in picked.filter(entry => entry.instrument.id === instrument.id)" :key="index" class="grid gap-4 border-l-[3px] border-[var(--pl-accent-text)] pl-4 sm:grid-cols-2">
                  <BaseSelect v-model="item.calibration_procedure_id" label="Procedimento" :error="form.errors[`items.${picked.indexOf(item)}.calibration_procedure_id`]" required>
                    <option :value="null">Escolher</option>
                    <option v-for="procedure in suitable(instrument)" :key="procedure.id" :value="procedure.id">{{ procedure.code }} · {{ procedure.title }}</option>
                  </BaseSelect>
                  <BaseInput v-model="item.condition_notes" label="Estado em que chegou" placeholder="Sem danos visíveis" maxlength="2000" />
                </div>
              </li>
            </ul>
          </div>
        </div>
      </section>

      <section class="pl-form-section">
        <header><h2 class="pl-d3">{{ own ? 'Condições da calibração' : 'O que ficou combinado' }}</h2><p>Estas condições aplicam-se aos instrumentos seleccionados. Pode ajustá-las em cada ordem.</p></header>
        <OrderFields :form="form" :today="today" :internal="own" :technicians="technicians" />
      </section>

      <NextStepBar label="Recepção">
        <template v-if="!picked.length">Escolha os instrumentos que chegaram.</template>
        <template v-else-if="without">Falta o procedimento de {{ counted(without, 'instrumento') }}.</template>
        <template v-else>{{ counted(picked.length, 'ordem', 'ordens') }} para abrir.</template>
        <template #actions>
          <Link :href="route('calibration.jobs.index')" class="ds-button ds-button-ghost">Cancelar</Link>
          <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !picked.length || without > 0">{{ form.processing ? 'A registar…' : 'Registar a recepção' }}</button>
        </template>
      </NextStepBar>
    </form>

    <SlideOver v-if="registering" title="Novo instrumento" :description="owner === 'own' ? 'Equipamento do laboratório' : customer?.label" :disabled="saving" @closed="registering = false">
      <template #content>
        <form id="instrument-quick" class="px-6 py-5" @submit.prevent="register">
          <p v-if="registrationError" role="alert" class="ds-alert ds-alert-danger mb-5">{{ registrationError }}</p>
          <p v-if="item && registration.inventory_item_id === item.id" class="mb-5 text-sm text-[var(--pl-muted)]">Ligado ao equipamento {{ item.internal_code || item.code }} do inventário.</p>
          <p v-if="item && registration.inventory_item_id === item.id && registration.errors.inventory_item_id" role="alert" class="ds-field-error">{{ registration.errors.inventory_item_id }}</p>
          <InstrumentFields :form="registration" :disciplines="disciplines" :procedures="procedures" :owner="false"
            :internal="own && !(item && registration.inventory_item_id === item.id)" />
        </form>
      </template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="saving" @click="registering = false">Voltar</button>
          <button type="submit" form="instrument-quick" class="ds-button ds-button-primary" :disabled="saving">{{ saving ? 'A registar…' : 'Registar e escolher' }}</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
