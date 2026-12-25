<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ComplaintFiles from '@/Components/customer-requests/ComplaintFiles.vue'
import Combobox from '@/Components/combobox.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { useComplaintFiles } from '@/Composables/useComplaintFiles'
import { complaintCategories, complaintSeverities, confidentiality } from '@/Support/complaints.mjs'
import { sampleTimestampInput } from '@/Utils/sampleEntryForm'

defineOptions({ layout: Layout })

const props = defineProps({
  labId: { type: Number, required: true },
  team: { type: Array, default: () => [] },
})

const now = sampleTimestampInput(new Date())
const form = useForm({
  context_lab_id: props.labId, category: 'other', subject_reference: '', expected_outcome: '', attachment_files: [],
  title: '',
  description: '',
  severity: 'medium',
  confidentiality_level: 'internal',
  reported_by_name: '',
  reported_by_email: '',
  received_at: now,
  customer_id: null,
  assigned_to_id: null,
})

const { fileError } = useComplaintFiles(form)
const customer = ref(null)
const owner = ref(null)
const people = computed(() => props.team.map(({ id, name }) => ({ value: id, label: name })))
watch(customer, option => { form.customer_id = option?.value ?? null })
watch(owner, option => { form.assigned_to_id = option?.value ?? null })

async function loadCustomers(query) {
  const response = await fetch(`${route('customers.getCustomer')}?q=${encodeURIComponent(query ?? '')}`, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('customer lookup failed')
  return (await response.json()).map(({ id, name, code }) => ({ value: id, label: code ? `${name} · ${code}` : name }))
}

function submit() {
  if (form.processing || fileError.value) return
  form.clearErrors('request')
  form.post(route('complaints.store'), {
    preserveScroll: true,
    onHttpException: () => { form.setError('request', 'Não foi possível registar. Actualize a página e verifique a autorização.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. O que escreveu foi mantido; tente novamente.'); return false },
  })
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="form">
    <Head title="Registar reclamação" />
    <PageHeader
      :trail="[{ title: 'Reclamações', url: route('complaints.index') }, { title: 'Registar' }]"
      title="Registar reclamação"
      lede="Escreva o que o cliente disse, nas palavras dele. A causa e a resposta tratam-se no dossier."
    />

    <form class="min-w-0" :aria-busy="form.processing" @submit.prevent="submit">
      <p v-if="form.errors.request" role="alert" class="ds-alert ds-alert-danger mb-6">{{ form.errors.request }}</p>
      <p v-else-if="form.hasErrors" role="alert" class="ds-alert ds-alert-danger mb-6">Reveja os campos assinalados. Nada foi guardado.</p>

      <section class="pl-form-section">
        <header>
          <h2 class="pl-d3">Quem reclama</h2>
          <p>Associe o cliente para consultar o histórico. Este registo fica no laboratório.</p>
        </header>
        <div class="pl-form-grid">
          <div class="ds-field-group">
            <Combobox v-model="customer" title-label="Cliente" :load-options="loadCustomers" :has-error="Boolean(form.errors.customer_id)" placeholder="Pesquisar por nome ou código" />
            <p v-if="form.errors.customer_id" class="ds-field-error" role="alert">{{ form.errors.customer_id }}</p>
          </div>
          <BaseInput v-model="form.received_at" type="datetime-local" label="Recebida em" :max="now" :error="form.errors.received_at" required />
          <BaseInput v-model="form.reported_by_name" label="Nome de quem reclama" autocomplete="off" :error="form.errors.reported_by_name" maxlength="255" required />
          <BaseInput v-model="form.reported_by_email" type="email" label="E-mail para a resposta" autocomplete="off" :error="form.errors.reported_by_email" maxlength="255" />
        </div>
      </section>

      <section class="pl-form-section">
        <header>
          <h2 class="pl-d3">O que reclama</h2>
          <p>Inclua a amostra, o certificado ou a data a que se refere, se os souber.</p>
        </header>
        <div class="pl-form-grid">
          <div class="pl-span-2"><BaseInput v-model="form.title" label="Assunto" placeholder="Certificado entregue depois do prazo" :error="form.errors.title" maxlength="255" required /></div>
          <div class="pl-span-2"><BaseTextarea v-model="form.description" label="Descrição" :error="form.errors.description" :rows="6" maxlength="5000" required /></div>
          <BaseSelect v-model="form.category" label="Tipo de reclamação" required :error="form.errors.category">
            <option v-for="(label, key) in complaintCategories" :key="key" :value="key">{{ label }}</option>
          </BaseSelect>
          <BaseInput v-model="form.subject_reference" label="Lote, amostra ou documento" :error="form.errors.subject_reference" maxlength="255" />
          <BaseTextarea v-model="form.expected_outcome" class="pl-span-2" label="Solução pretendida pelo cliente" :error="form.errors.expected_outcome" :rows="2" maxlength="2000" />
          <ComplaintFiles :form="form" class="pl-span-2" label="Documentos recebidos" />
          <fieldset class="pl-span-2 min-w-0">
            <legend class="ds-field-label">Severidade <span class="ds-field-required" aria-hidden="true">*</span></legend>
            <div class="pl-choices mt-2">
              <label v-for="(item, key) in complaintSeverities" :key="key" class="pl-choice">
                <RadioInput v-model="form.severity" name="severity" :value="key" />
                <span><strong>{{ item.label }}</strong><small>{{ item.guidance }}</small></span>
              </label>
            </div>
            <p v-if="form.errors.severity" class="ds-field-error" role="alert">{{ form.errors.severity }}</p>
          </fieldset>
        </div>
      </section>

      <section class="pl-form-section">
        <header>
          <h2 class="pl-d3">Quem trata</h2>
          <p>Escolha alguém que não tenha feito o trabalho reclamado.</p>
        </header>
        <div class="pl-form-grid">
          <div class="ds-field-group">
            <Combobox v-model="owner" title-label="Responsável" :options="people" :has-error="Boolean(form.errors.assigned_to_id)" placeholder="Pesquisar no laboratório" />
            <p v-if="form.errors.assigned_to_id" class="ds-field-error" role="alert">{{ form.errors.assigned_to_id }}</p>
          </div>
          <BaseSelect v-model="form.confidentiality_level" label="Confidencialidade" :error="form.errors.confidentiality_level" required>
            <option v-for="(label, key) in confidentiality" :key="key" :value="key">{{ label }}</option>
          </BaseSelect>
        </div>
      </section>

      <NextStepBar label="Registo">
        O responsável recebe um aviso assim que registar.
        <template #actions>
          <Link :href="route('complaints.index')" class="ds-button ds-button-ghost">Cancelar</Link>
          <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A registar…' : 'Registar reclamação' }}</button>
        </template>
      </NextStepBar>
    </form>
  </div>
</template>
