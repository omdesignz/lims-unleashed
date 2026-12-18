<script setup>
import Modal from '@/Components/modal.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { DialogTitle } from '@headlessui/vue'
import { useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import { Undo2 } from '@lucide/vue'

const props = defineProps({
  revision: { type: Object, required: true },
  certificate: { type: Object, required: true },
  approvers: { type: Array, required: true },
  revisionAccess: { type: Object, required: true },
})

const emit = defineEmits(['close'])
const actor = props.approvers[0]
const withdrawn = props.certificate.current_revision?.change_type === 'WITHDRAWN'
const restorableFields = computed(() => [
  { name: 'obs', label: 'Observações', value: props.revision.historical.obs },
  { name: 'extra_data', label: 'Dados adicionais', value: props.revision.historical.extra_data },
].filter(field => field.name in props.revision.historical && (props.certificate[field.name] ?? null) !== (field.value ?? null)))

const form = useForm({
  selected_fields: restorableFields.value.map(field => field.name),
  change_category: withdrawn ? 'REISSUE' : 'CORRECTION',
  iso_section: '7.8.8',
  risk_assessment: '',
  restore_reason: '',
  confirmed: false,
})

function submit() {
  if (form.processing || !form.confirmed || !form.selected_fields.length) return
  const approvalData = {
    approved_by_id: actor.id,
    iso_section: form.iso_section,
    change_category: form.change_category,
    risk_assessment: form.risk_assessment,
    restore_scope: 'SELECTIVE',
    selected_fields: form.selected_fields,
  }
  form.transform(data => ({
    ...props.revisionAccess,
    restore_reason: data.restore_reason,
    confirmed: data.confirmed,
    approval_data: approvalData,
  })).post(route('qualitycertificates.iso-revisions.restore', [props.certificate.id, props.revision.id]), {
    preserveScroll: true,
    onSuccess: () => emit('close'),
  })
}
</script>

<template>
  <Modal show :closeable="!form.processing" @close="emit('close')">
    <form @submit.prevent="submit">
      <header class="space-y-2 border-b border-[var(--pl-line)] p-5">
        <DialogTitle class="pl-d3">Repor dados da versão {{ revision.version }}</DialogTitle>
        <p class="text-sm text-[var(--pl-muted)]">A reposição cria uma nova revisão de {{ certificate.code }}. A assinatura e a identificação do boletim mantêm-se.</p>
      </header>

      <div v-if="restorableFields.length" class="space-y-4 p-5">
        <fieldset class="space-y-3">
          <legend class="font-semibold">Campos diferentes da versão em vigor</legend>
          <label v-for="field in restorableFields" :key="field.name" class="flex cursor-pointer items-start gap-3 border border-[var(--pl-line)] p-3">
            <CheckboxInput v-model="form.selected_fields" :value="field.name" class="mt-1 shrink-0" />
            <span class="min-w-0 space-y-1 text-sm wrap-anywhere">
              <strong class="block">{{ field.label }}</strong>
              <span class="block text-[var(--pl-muted)]">Actual · {{ certificate[field.name] || 'Sem valor' }}</span>
              <span class="block font-medium">Reposição · {{ field.value || 'Sem valor' }}</span>
            </span>
          </label>
        </fieldset>
        <div class="grid gap-4 sm:grid-cols-2">
          <BaseSelect v-model="form.change_category" label="Categoria" :disabled="withdrawn" required>
            <option value="CORRECTION">Correcção</option>
            <option v-if="certificate.validated_at" value="REISSUE">Reemissão</option>
            <option value="EMERGENCY">Emergência</option>
            <option value="REGULATORY">Exigência regulamentar</option>
          </BaseSelect>
          <BaseSelect v-model="form.risk_assessment" label="Risco avaliado" required>
            <option value="">Seleccionar risco</option>
            <option value="LOW">Baixo</option>
            <option value="MEDIUM">Médio</option>
            <option value="HIGH">Elevado</option>
            <option value="CRITICAL">Crítico</option>
          </BaseSelect>
        </div>
        <BaseInput v-model="form.iso_section" label="Referência da norma ou procedimento" required maxlength="100" />
        <BaseTextarea v-model="form.restore_reason" label="Motivo da reposição" hint="Mínimo de 20 caracteres. Este motivo será apresentado no relatório."
          minlength="20" maxlength="1000" required />
        <label class="flex cursor-pointer items-start gap-3 text-sm">
          <CheckboxInput v-model="form.confirmed" required class="mt-1" />
          <span>Eu, {{ actor.name }}, confirmo a reposição dos campos seleccionados{{ withdrawn ? ' e a reemissão do boletim' : '' }}.</span>
        </label>
        <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors).join(' ') }}</p>
      </div>
      <p v-else class="p-5 text-sm">Os campos que podem ser repostos já têm os mesmos valores na versão em vigor.</p>

      <footer class="flex flex-wrap justify-end gap-2 border-t border-[var(--pl-line)] p-4">
        <button class="ds-button ds-button-secondary" type="button" :disabled="form.processing" @click="emit('close')">{{ restorableFields.length ? 'Cancelar' : 'Fechar' }}</button>
        <button v-if="restorableFields.length" type="submit" class="ds-button ds-button-primary"
          :disabled="form.processing || !form.confirmed || !form.selected_fields.length || !form.risk_assessment">
          <Undo2 class="size-4" aria-hidden="true" />{{ form.processing ? 'A repor…' : 'Confirmar reposição' }}
        </button>
      </footer>
    </form>
  </Modal>
</template>
