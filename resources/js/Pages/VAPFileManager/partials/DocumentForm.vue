<script setup>
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { confidentiality, revisionGuard } from '@/Support/documents.mjs'

/** What identifies a document and how it is controlled. Its state is not set here: it follows review and approval. */
const props = defineProps({
  document: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  types: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  canOpen: Boolean,
})
const emit = defineEmits(['closed'])
const locked = props.document.requires_review && props.document.state === 'effective'
const fields = ['requires_review', 'document_number', 'document_type', 'category', 'confidentiality_level', 'owner_id', 'is_controlled', 'requires_periodic_review', 'review_interval_months', 'review_due_at', 'lab_access', 'requires_acknowledgement']
const form = useForm({ ...Object.fromEntries(fields.map(field => [field, props.document[field]])), years: props.document.retention_period_days ? Math.round((props.document.retention_period_days / 365) * 10) / 10 : null })
const submit = () => form.transform(({ years, lab_access, ...data }) => ({
  ...data, ...revisionGuard(props.document), ...(props.canOpen ? { lab_access } : {}),
  retention_period_days: years === null || years === '' ? null : Math.round(Number(String(years).replace(',', '.')) * 365),
})).put(route('files.metadata.update', props.document.id), { preserveScroll: true, onSuccess: () => emit('closed') })
</script>

<template>
  <FormPanel :form="form" title="Dados do documento" size="wide" :general="['file', 'version_id', 'context_lab_id', 'control_revision', 'requires_review']" @submit="submit" @closed="emit('closed')">
    <p v-if="locked" class="text-sm pl-muted">Para alterar a identificação ou o controlo de uma revisão em vigor, prepare uma nova revisão.</p>
    <section class="pl-form-section"><header><h3>Identificação</h3></header><div class="pl-form-grid">
      <BaseInput v-model="form.document_number" :disabled="locked" label="Número" maxlength="255" :error="form.errors.document_number" />
      <BaseInput v-model="form.document_type" :disabled="locked" label="Tipo" list="edit-types" maxlength="255" :error="form.errors.document_type" />
      <BaseInput v-model="form.category" :disabled="locked" label="Categoria" list="edit-categories" maxlength="255" :error="form.errors.category" />
      <RecordSelect v-model="form.owner_id" :records="people" label="Responsável" :error="form.errors.owner_id" />
      <datalist id="edit-types"><option v-for="type in types" :key="type" :value="type" /></datalist><datalist id="edit-categories"><option v-for="category in categories" :key="category" :value="category" /></datalist>
    </div></section>
    <section class="pl-form-section"><header><h3>Quem o consulta</h3></header><div class="pl-form-grid">
      <BaseSelect v-model="form.confidentiality_level" :disabled="locked" label="Classificação" :error="form.errors.confidentiality_level"><option v-for="(label, key) in confidentiality" :key="key" :value="key">{{ label }}</option></BaseSelect>
      <div class="pl-choices pl-span-2">
        <label v-if="canOpen" class="pl-choice"><CheckboxInput v-model="form.lab_access" class="ds-checkbox" /><span><strong>Aberto a todo o laboratório</strong><small>Qualquer pessoa consulta a revisão em vigor, e só essa.</small></span></label>
        <label class="pl-choice"><CheckboxInput v-model="form.requires_acknowledgement" class="ds-checkbox" /><span><strong>Pedir confirmação de leitura</strong><small>Cada pessoa com acesso confirma que leu cada nova revisão.</small></span></label>
      </div>
    </div></section>
    <section class="pl-form-section"><header><h3>Controlo</h3></header><div class="pl-form-grid">
      <div class="pl-choices pl-span-2">
        <label class="pl-choice"><CheckboxInput v-model="form.requires_review" :disabled="!canOpen || document.requires_review" class="ds-checkbox" /><span><strong>Parecer independente</strong><small>Exige parecer favorável antes da aprovação. Uma vez activado, aplica-se às próximas revisões.</small></span></label>
        <label class="pl-choice"><CheckboxInput v-model="form.is_controlled" :disabled="locked" class="ds-checkbox" /><span><strong>Documento controlado</strong><small>Entra na lista mestra quando está em vigor.</small></span></label>
        <label class="pl-choice"><CheckboxInput v-model="form.requires_periodic_review" :disabled="locked" class="ds-checkbox" /><span><strong>Revisão periódica</strong><small>Avisa quando chega a data de o reler.</small></span></label>
      </div>
      <template v-if="form.requires_periodic_review">
        <BaseInput v-model="form.review_interval_months" label="Rever a cada (meses)" type="number" min="1" max="120" :error="form.errors.review_interval_months" />
        <BaseInput v-if="!document.in_force" v-model="form.review_due_at" label="Próxima revisão" type="date" :error="form.errors.review_due_at" />
      </template>
      <BaseInput v-model="form.years" label="Conservar depois de deixar de ser usado (anos)" inputmode="decimal" :error="form.errors.retention_period_days" />
    </div></section>
  </FormPanel>
</template>
