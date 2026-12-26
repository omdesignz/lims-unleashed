<script setup>
import { formatCurrency as currency, formatQuantity, laboratoryTime, laboratoryTimeZone } from '@/Utils/presentation.mjs'
import DocumentPreview from '@/Components/documents/DocumentPreview.vue'
import { computed, reactive, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { DialogTitle } from '@headlessui/vue'
import { Download, FileText } from '@lucide/vue'
import { trans } from 'laravel-vue-i18n'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import Modal from '@/Components/modal.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DataTable from '@/Components/tables/DataTable.vue'

defineOptions({ layout: false })

const props = defineProps({
  proposal: { type: Object, required: true },
  company: { type: Object, required: true },
  isExpired: Boolean,
  parsedTemplateContent: String,
})

const label = key => trans('gestlab.general.labels.vap_proposals.public.' + key)
const date = (value, withTime = false) => value ? laboratoryTime(value).toLocaleString('pt-AO', {
  dateStyle: 'medium', timeStyle: withTime ? 'short' : undefined, timeZone: laboratoryTimeZone,
}) : '—'

const details = computed(() => [
  [label('customer_info'), [
    [label('customer_code'), props.proposal.customer?.code],
    [label('service_location'), props.proposal.service_location],
    [label('warehouse'), props.proposal.warehouse?.address || props.proposal.warehouse?.name],
    [label('withhold_tax'), props.proposal.withhold_tax ? 'Sim' : 'Não'],
  ]],
  [label('lab_info'), [
    [label('department'), props.proposal.department?.name],
    ['Responsável', props.proposal.user?.name],
    [label('tolerance_days'), props.proposal.tolerance_days],
    [label('pricing_mode'), label(props.proposal.use_matrix_price ? 'matrix' : 'parameter')],
  ]],
])
const bank = computed(() => [
  [label('bank_name'), props.company.bank_name],
  [label('bank_account_name'), props.company.bank_account_name],
  [label('bank_account_number'), props.company.bank_account_number],
  ['IBAN', props.company.bank_iban],
  ['SWIFT', props.company.bank_swift],
].filter(([, value]) => value))

const agreement = reactive({ confidentiality: false, impartiality: false, nondisclosure: false })
const canDecide = computed(() => !props.isExpired && !props.proposal.compliance_agreement?.acknowledged_at
  && ['SENT', 'VIEWED', 'REVISED'].includes(props.proposal.status))
const allChecked = computed(() => Object.values(agreement).every(Boolean))
const rejecting = ref(false)
const reason = ref('')
const busy = ref(false)
const error = ref('')

async function submitDecision(accept) {
  if (!canDecide.value || busy.value || (accept ? !allChecked.value : reason.value.trim().length < 10)) return
  busy.value = true
  error.value = ''
  try {
    const response = await fetch(route(accept ? 'proposals.api.accept' : 'proposals.api.reject', props.proposal.unique_hash), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
      },
      body: JSON.stringify(accept ? agreement : { reason: reason.value.trim() }),
    })
    const data = await response.json()
    if (response.ok && data.success === true) {
      window.location.assign(route('vap-proposals.public.thankyou', props.proposal.unique_hash))
      return
    }
    error.value = data.errors?.reason?.[0] || data.message || 'Não foi possível registar a decisão.'
  } catch {
    error.value = 'Não foi possível confirmar o registo. Verifique a ligação e consulte o estado da proposta antes de tentar novamente.'
  }
  busy.value = false
}
</script>

<template>
  <main class="min-h-screen bg-[var(--ds-canvas)] px-4 py-4 text-sm text-[var(--ds-text)] sm:p-8">
    <Head :title="proposal.proposal_number" />
    <article class="mx-auto grid max-w-5xl gap-4 [overflow-wrap:anywhere] sm:gap-6">
      <header class="flex flex-wrap items-center justify-between gap-4">
        <div class="flex min-w-0 items-center gap-3">
          <img v-if="company.logo_url" class="size-12 shrink-0 object-contain" :src="company.logo_url" alt="" />
          <FileText v-else class="size-8 shrink-0 text-[var(--pl-accent)]" aria-hidden="true" />
          <div>
            <p class="text-base font-semibold">{{ company.name }}</p>
            <p v-if="company.tagline" class="ds-copy">{{ company.tagline }}</p>
          </div>
        </div>
        <a class="ds-button ds-button-secondary min-h-11" :href="route('vap-proposals.public.download', proposal.unique_hash)" target="_blank" rel="noopener">
          <Download class="size-4" aria-hidden="true" /> {{ label('download_pdf') }}<span class="sr-only"> (novo separador)</span>
        </a>
      </header>

      <section class="ds-card min-w-0 space-y-5 p-5 sm:p-8">
        <div class="flex flex-wrap items-center gap-3">
          <span class="font-semibold tabular-nums">{{ proposal.proposal_number }}</span>
          <StatusChip :tone="isExpired || proposal.status === 'REJECTED' ? 'bad' : proposal.status === 'ACCEPTED' ? 'ok' : 'run'">
            {{ isExpired ? label('proposal_expired') : proposal.status_badge.text }}
          </StatusChip>
        </div>
        <div class="flex flex-wrap items-end justify-between gap-4">
          <div class="min-w-0 flex-1 basis-80">
            <h1 class="ds-heading text-2xl sm:text-3xl">{{ label('proposal_for') }} {{ proposal.customer?.name }}</h1>
            <p class="ds-copy mt-2 flex flex-wrap gap-x-4 gap-y-1">
              <span>{{ label('created_on') }} {{ date(proposal.created_at) }}</span>
              <span v-if="proposal.expiry_date">{{ label('valid_until') }} {{ date(proposal.expiry_date) }}</span>
            </p>
          </div>
          <div><p class="ds-copy">{{ label('total_amount') }}</p><strong class="text-2xl tabular-nums">{{ currency(proposal.total) }}</strong></div>
        </div>
        <p v-if="isExpired" class="font-medium text-[var(--pl-bad)]">{{ label('expired_warning') }}</p>
        <div class="grid gap-5 border-t border-[var(--ds-border)] pt-5 md:grid-cols-2 md:gap-8">
          <section v-for="[title, rows] in details" :key="title">
            <h2 class="mb-3 text-base font-semibold">{{ title }}</h2>
            <dl class="grid gap-2">
              <div v-for="[term, value] in rows" :key="term" class="flex justify-between gap-4">
                <dt class="shrink-0 text-[var(--ds-text-muted)]">{{ term }}</dt>
                <dd class="text-right font-medium">{{ value ?? '—' }}</dd>
              </div>
            </dl>
          </section>
        </div>
      </section>

      <section class="ds-card min-w-0 overflow-hidden">
        <h2 class="p-5 text-xl font-semibold sm:px-8">{{ label('service_items') }} ({{ proposal.items.length }})</h2>
        <div class="overflow-x-auto">
          <DataTable>
            <thead><tr>
              <th v-for="key in ['item_description', 'standard', 'quantity', 'unit_price', 'discount', 'tax', 'total']" :key="key" scope="col">{{ label(key) }}</th>
            </tr></thead>
            <tbody class="tabular-nums">
              <tr v-for="item in proposal.items" :key="item.id">
                <td><strong>{{ item.item_description }}</strong><p v-if="item.obs" class="ds-copy whitespace-pre-line">{{ item.obs }}</p></td>
                <td>{{ item.standard?.code || '—' }}</td>
                <td>{{ formatQuantity(item.qty) }} {{ item.unit?.code }}</td>
                <td>{{ currency(item.unit_price) }}</td>
                <td>
                  {{ currency(item.discount_amount) }}
                  <span v-if="item.discount_percentage > 0">({{ formatQuantity(item.discount_percentage) }}%)</span>
                </td>
                <td>{{ item.charge_tax ? currency(item.tax_amount) + ' (' + formatQuantity(item.tax_percentage) + '%)' : 'Isento ' + (item.exemption_code || '') }}</td>
                <td class="font-semibold">{{ currency(item.total) }}</td>
              </tr>
              <tr v-if="!proposal.items.length"><td colspan="7">Sem serviços discriminados.</td></tr>
            </tbody>
          </DataTable>
        </div>
        <div class="grid gap-4 p-5 md:grid-cols-2 sm:p-8">
          <div>
            <p class="ds-copy">{{ label('taxable_items') }} · {{ proposal.items.filter(item => item.charge_tax).length }}</p>
            <p v-if="proposal.obs" class="mt-4 whitespace-pre-line">{{ proposal.obs }}</p>
          </div>
          <dl class="grid gap-2 tabular-nums">
            <div class="flex justify-between gap-3"><dt>{{ label('subtotal') }}</dt><dd>{{ currency(proposal.sub_total) }}</dd></div>
            <div v-if="proposal.discount > 0" class="flex justify-between gap-3"><dt>Desconto nos serviços</dt><dd>−{{ currency(proposal.discount) }}</dd></div>
            <div v-if="proposal.global_discount_amount > 0" class="flex justify-between gap-3">
              <dt>Desconto global <span v-if="proposal.global_discount_percentage > 0">({{ formatQuantity(proposal.global_discount_percentage) }}%)</span></dt>
              <dd>−{{ currency(proposal.global_discount_amount) }}</dd>
            </div>
            <div class="flex justify-between gap-3"><dt>{{ label('total_tax') }}</dt><dd>{{ currency(proposal.tax) }}</dd></div>
            <div v-if="proposal.withholding_tax_amount > 0" class="flex justify-between gap-3">
              <dt>Retenção na fonte <span v-if="proposal.withholding_tax_percentage > 0">({{ formatQuantity(proposal.withholding_tax_percentage) }}%)</span></dt>
              <dd>−{{ currency(proposal.withholding_tax_amount) }}</dd>
            </div>
            <div class="flex justify-between gap-3 border-t border-[var(--ds-border)] pt-3 text-base font-semibold"><dt>{{ label('total') }}</dt><dd>{{ currency(proposal.total) }}</dd></div>
          </dl>
        </div>
      </section>

      <section v-if="bank.length || company.bank_details" class="ds-card min-w-0 p-5 sm:p-8">
        <h2 class="mb-3 text-xl font-semibold">{{ label('banking_details') }}</h2>
        <dl class="grid gap-3 sm:grid-cols-2">
          <div v-for="[term, value] in bank" :key="term"><dt class="ds-copy">{{ term }}</dt><dd class="font-medium">{{ value }}</dd></div>
        </dl>
        <p v-if="company.bank_details" class="mt-3 whitespace-pre-line">{{ company.bank_details }}</p>
      </section>

      <details v-if="parsedTemplateContent" class="ds-card min-w-0 px-5 sm:px-8">
        <summary class="cursor-pointer py-4 text-base font-semibold">Consultar documento integral</summary>
        <DocumentPreview class="mb-5" title="Documento integral da proposta" :content="parsedTemplateContent" />
      </details>

      <form v-if="canDecide" class="ds-card min-w-0 space-y-4 p-5 sm:p-8" :aria-busy="busy" @submit.prevent="submitDecision(true)">
        <fieldset class="grid gap-3" :disabled="busy">
          <legend class="mb-3 text-xl font-semibold">{{ label('compliance_agreement') }}</legend>
          <label v-for="(_, key) in agreement" :key="key" class="flex min-h-11 cursor-pointer items-start gap-3">
            <CheckboxInput v-model="agreement[key]" :name="key" class="mt-1" required />
            <span>{{ label(key + '_text') }}</span>
          </label>
        </fieldset>
        <p v-if="error && !rejecting" class="ds-field-error" role="alert">{{ error }}</p>
        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
          <button type="button" class="ds-button ds-button-secondary min-h-11" :disabled="busy" @click="rejecting = true; error = ''">{{ label('reject_proposal') }}</button>
          <button class="ds-button ds-button-primary min-h-11" type="submit" :disabled="busy || !allChecked">{{ busy && !rejecting ? 'A registar…' : label('accept_proposal') }}</button>
        </div>
      </form>
      <section v-else-if="proposal.compliance_agreement?.acknowledged_at || ['ACCEPTED', 'REJECTED'].includes(proposal.status)" class="ds-card p-5 sm:p-8">
        <h2 class="text-xl font-semibold">{{ label(proposal.status === 'REJECTED' ? 'proposal_rejected' : 'proposal_accepted') }}</h2>
        <p v-if="proposal.compliance_agreement?.acknowledged_at">{{ label('signed_on') }} {{ date(proposal.compliance_agreement.acknowledged_at, true) }}</p>
        <p v-if="proposal.compliance_agreement?.rejected_at">{{ date(proposal.compliance_agreement.rejected_at, true) }}</p>
        <p v-if="proposal.compliance_agreement?.rejection_reason && !proposal.obs?.includes(proposal.compliance_agreement.rejection_reason)" class="mt-2">{{ proposal.compliance_agreement.rejection_reason }}</p>
      </section>

      <footer class="ds-copy py-4 text-center">
        <p>© {{ new Date().getFullYear() }} {{ company.name }}</p>
        <p>{{ [company.address, company.phone, company.email].filter(Boolean).join(' · ') }}</p>
      </footer>
    </article>

    <Modal :show="rejecting" :closeable="!busy" max-width="lg" @close="rejecting = false; error = ''">
      <form class="space-y-5 p-5 sm:p-6" :aria-busy="busy" @submit.prevent="submitDecision(false)">
        <DialogTitle class="text-xl font-semibold">{{ label('reject_proposal') }}</DialogTitle>
        <BaseTextarea v-model="reason" :label="label('reject_reason')" :placeholder="label('reject_reason_placeholder')" hint="Mínimo de 10 caracteres."
          :error="error" required minlength="10" :disabled="busy" />
        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
          <button type="button" class="ds-button ds-button-secondary min-h-11" :disabled="busy" @click="rejecting = false; error = ''">Cancelar</button>
          <button type="submit" class="ds-button ds-button-danger min-h-11" :disabled="busy || reason.trim().length < 10">{{ busy ? 'A registar…' : label('confirm_reject') }}</button>
        </div>
      </form>
    </Modal>
  </main>
</template>
