<script setup>
import { computed, ref, watch } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import { equipmentPrefill } from '@/Support/calibrationJobs.mjs'

/** An instrument: what it is, whose it is, and what it has to comply with. */
const props = defineProps({
  form: { type: Object, required: true },
  disciplines: { type: Object, required: true },
  procedures: { type: Array, default: () => [] },
  /** Inside the reception form the owner is already chosen. */
  owner: { type: Boolean, default: true },
  internal: Boolean,
  customerName: { type: String, default: '' },
  itemName: { type: String, default: '' },
})

const holder = ref(props.internal || props.form.inventory_item_id || (props.form.id && !props.form.customer_id) ? 'own' : 'customer')
const customer = ref(props.form.customer_id ? { value: props.form.customer_id, label: props.customerName } : null)
const item = ref(props.form.inventory_item_id ? { value: props.form.inventory_item_id, label: props.itemName } : null)
watch(customer, option => { props.form.customer_id = option?.value ?? null })
watch(item, (option, previous) => {
  Object.assign(props.form, equipmentPrefill(props.form, option?.record, previous?.record))
})
watch(holder, value => { if (value === 'own') customer.value = null; else item.value = null })
const suitable = computed(() => props.procedures.filter(procedure => procedure.discipline === props.form.discipline || procedure.id === props.form.calibration_procedure_id))

async function fetchOptions(url, describe) {
  const response = await fetch(url, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('lookup failed')
  const body = await response.json()
  return (body.data ?? body).map(describe)
}
const loadCustomers = query => fetchOptions(`${route('customers.getCustomer')}?q=${encodeURIComponent(query ?? '')}`, ({ id, name, code }) => ({ value: id, label: code ? `${name} · ${code}` : name }))
const loadItems = query => fetchOptions(`${route('calibration.instruments.equipment')}?q=${encodeURIComponent(query ?? '')}`, record => ({
  value: record.id, record, label: [record.internal_code || record.code, record.name, record.serial_number].filter(Boolean).join(' · '),
}))
</script>

<template>
  <div class="grid gap-8">
    <section v-if="owner || internal" class="pl-form-grid">
      <fieldset v-if="owner" class="pl-span-2 min-w-0">
        <legend class="ds-field-label">De quem é</legend>
        <div class="pl-choices mt-2">
          <label class="pl-choice"><RadioInput v-model="holder" name="holder" value="customer" /><span><strong>De um cliente</strong><small>Calibração prestada como serviço.</small></span></label>
          <label class="pl-choice"><RadioInput v-model="holder" name="holder" value="own" /><span><strong>Do laboratório</strong><small>Associe a ficha para acompanhar a disponibilidade e a verificação.</small></span></label>
        </div>
      </fieldset>
      <div v-if="holder === 'customer'" class="pl-span-2 ds-field-group">
        <Combobox v-model="customer" title-label="Cliente" :load-options="loadCustomers" :has-error="Boolean(form.errors.customer_id)" placeholder="Nome ou código" />
        <p v-if="form.errors.customer_id" class="ds-field-error" role="alert">{{ form.errors.customer_id }}</p>
      </div>
      <div v-else class="pl-span-2 ds-field-group">
        <Combobox v-model="item" title-label="Equipamento do inventário" :load-options="loadItems" :has-error="Boolean(form.errors.inventory_item_id)" placeholder="Nome, código ou série" />
        <p v-if="form.errors.inventory_item_id" class="ds-field-error" role="alert">{{ form.errors.inventory_item_id }}</p>
      </div>
    </section>

    <section class="pl-form-grid" aria-label="Identificação">
      <div class="pl-span-2"><BaseInput v-model="form.name" label="Instrumento" placeholder="Balança analítica" :error="form.errors.name" maxlength="200" required /></div>
      <BaseSelect v-model="form.discipline" label="Grandeza" :error="form.errors.discipline" required>
        <option v-for="(label, key) in disciplines" :key="key" :value="key">{{ label }}</option>
      </BaseSelect>
      <BaseSelect v-model="form.calibration_procedure_id" label="Procedimento habitual" :error="form.errors.calibration_procedure_id">
        <option :value="null">Escolher na recepção</option>
        <option v-for="procedure in suitable" :key="procedure.id" :value="procedure.id">{{ procedure.code }} · {{ procedure.title }}</option>
      </BaseSelect>
      <BaseInput v-model="form.manufacturer" label="Marca" :error="form.errors.manufacturer" maxlength="120" />
      <BaseInput v-model="form.model" label="Modelo" :error="form.errors.model" maxlength="120" />
      <BaseInput v-model="form.serial_number" label="N.º de série" :error="form.errors.serial_number" maxlength="120" />
      <BaseInput v-model="form.customer_tag" :label="holder === 'own' ? 'Referência interna' : 'Código que o cliente usa'" :error="form.errors.customer_tag" maxlength="120" />
      <BaseInput v-model="form.location" label="Onde está" :error="form.errors.location" maxlength="200" />
      <BaseInput v-model="form.code" label="Código no laboratório" placeholder="Atribuído ao guardar" :error="form.errors.code" maxlength="30" />
    </section>

    <section class="pl-form-grid" aria-label="Escala">
      <BaseInput v-model="form.unit" label="Unidade" placeholder="g, °C, bar, mm" :error="form.errors.unit" maxlength="20" required />
      <BaseInput v-model="form.resolution" label="Resolução" inputmode="decimal" :error="form.errors.resolution" hint="O passo mais pequeno que o instrumento mostra." />
      <BaseInput v-model="form.range_min" label="Mínimo da escala" inputmode="decimal" :error="form.errors.range_min" />
      <BaseInput v-model="form.range_max" label="Máximo da escala" inputmode="decimal" :error="form.errors.range_max" hint="Os pontos em percentagem calculam-se sobre a escala." />
    </section>

    <section class="pl-form-grid" aria-label="Exigências">
      <BaseInput v-model="form.accuracy_class" label="Classe de exactidão" placeholder="Classe 1, E2, grau 0" :error="form.errors.accuracy_class" maxlength="60" />
      <BaseInput v-model="form.interval_months" type="number" min="1" max="120" label="Calibrar a cada, em meses" :hint="form.inventory_item_id && !form.interval_months ? 'Sem intervalo, a validade será decidida na ficha do equipamento.' : ''" :error="form.errors.interval_months" />
      <fieldset class="pl-span-2 min-w-0">
        <legend class="ds-field-label">Erro máximo admissível</legend>
        <p class="ds-field-hint">As parcelas somam-se. Sem nenhuma, vale a tolerância do procedimento.</p>
        <div class="mt-3 grid gap-4 sm:grid-cols-3">
          <BaseInput v-model="form.tolerance.absolute" :label="`Fixo, ${form.unit || 'unidade'}`" inputmode="decimal" :error="form.errors['tolerance.absolute']" />
          <BaseInput v-model="form.tolerance.percent_reading" label="% da leitura" inputmode="decimal" :error="form.errors['tolerance.percent_reading']" />
          <BaseInput v-model="form.tolerance.percent_span" label="% da escala" inputmode="decimal" :error="form.errors['tolerance.percent_span']" />
        </div>
      </fieldset>
      <BaseSelect v-if="form.id" v-model="form.status" label="Estado" :error="form.errors.status">
        <option value="active">Em serviço</option>
        <option value="retired">Retirado</option>
      </BaseSelect>
      <div class="pl-span-2"><BaseTextarea v-model="form.notes" label="Notas" :rows="3" :error="form.errors.notes" maxlength="4000" /></div>
    </section>
  </div>
</template>
