<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Check, FileCheck2, ShieldCheck } from '@lucide/vue'

defineOptions({ layout: Layout })

const props = defineProps({
  certificate: { type: Object, required: true },
  revisionAccess: { type: Object, required: true },
  approvers: { type: Array, required: true },
})

const returnUrl = route('qualitycertificates.iso-revisions.index', props.certificate.id)
const withdrawn = props.certificate.current_revision?.change_type === 'WITHDRAWN'
const actor = props.approvers[0]
const form = useForm({
  change_type: withdrawn ? 'REISSUED' : '',
  change_reason: '',
  iso_section: '7.8.8',
  risk_assessment: '',
  fields: {},
  approved_by_id: actor.id,
  ...props.revisionAccess,
})
const discard = ref(false)
const fieldDefinitions = [
  { name: 'obs', label: 'Observações', limit: 5000, hint: 'Estas observações constam do boletim entregue ao cliente.' },
  { name: 'extra_data', label: 'Dados adicionais', limit: 20000, hint: 'Introduza um objecto JSON ou deixe em branco para limpar o valor.' },
]
const withdrawal = computed(() => form.change_type === 'WITHDRAWN')
const workflowSteps = computed(() => [
  { label: 'Identificar a alteração', done: Boolean(form.change_type && form.risk_assessment && form.iso_section.trim()) },
  { label: 'Justificar a revisão', done: form.change_reason.trim().length >= 10 },
  { label: withdrawal.value ? 'Retirar o boletim' : 'Rever os campos', done: withdrawal.value || form.change_type === 'REISSUED' ||
    Object.keys(form.fields).some(key => form.fields[key] !== (props.certificate[key] ?? '')) },
])

function toggleField(key) {
  if (key in form.fields) delete form.fields[key]
  else form.fields[key] = props.certificate[key] ?? ''
  form.clearErrors('fields', 'fields.' + key)
}

function submit() {
  if (form.processing) return
  if (!workflowSteps.value[2].done) {
    form.setError('fields', 'Seleccione um campo e altere o valor antes de confirmar.')
    return
  }
  form.transform(data => ({ ...data, fields: withdrawal.value ? {} : data.fields }))
    .post(route('qualitycertificates.iso-revisions.store', props.certificate.id))
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :trail="[{ title: 'Revisões', url: returnUrl }, { title: 'Nova revisão' }]" title="Nova revisão" :lede="certificate.code">
      <template #badges>
        <span class="ds-badge">{{ certificate.current_revision ? 'v' + certificate.current_revision.version : 'Original' }}</span>
      </template>
    </PageHeader>

    <form class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_18rem]" @submit.prevent="submit">
      <div class="min-w-0 space-y-5">
        <section class="ds-card space-y-4 p-4 sm:p-6">
          <h2 class="pl-d3">Motivo da alteração</h2>
          <div class="grid gap-4 sm:grid-cols-2">
            <BaseSelect id="change-type" v-model="form.change_type" label="Tipo de alteração" :error="form.errors.change_type" required>
              <option v-if="!withdrawn" value="">Seleccionar tipo</option>
              <option v-if="!withdrawn" value="UPDATED">Actualização</option>
              <option v-if="!withdrawn" value="CORRECTED">Correcção</option>
              <option v-if="certificate.validated_at" value="REISSUED">Reemissão</option>
              <option v-if="certificate.validated_at && !withdrawn" value="WITHDRAWN">Retirada</option>
            </BaseSelect>
            <BaseSelect id="revision-risk" v-model="form.risk_assessment" label="Risco avaliado" :error="form.errors.risk_assessment" required>
              <option value="">Seleccionar risco</option>
              <option value="LOW">Baixo</option>
              <option value="MEDIUM">Médio</option>
              <option value="HIGH">Elevado</option>
              <option value="CRITICAL">Crítico</option>
            </BaseSelect>
          </div>
          <BaseTextarea id="revision-reason" v-model="form.change_reason" label="Justificação" placeholder="Indique o que muda e porquê." required minlength="10" maxlength="1000"
            :error="form.errors.change_reason" :hint="'Mínimo de 10 caracteres. ' + form.change_reason.length + ' de 1000. O motivo acompanha a revisão no relatório.'" />
          <BaseInput v-model="form.iso_section" label="Referência da norma ou procedimento" required maxlength="100" :error="form.errors.iso_section" />
        </section>

        <section v-if="withdrawal" class="ds-card space-y-2 p-4 sm:p-6" role="status">
          <h2 class="pl-d3 text-[var(--pl-bad)]">Suspender a entrega</h2>
          <p class="text-sm">A retirada bloqueia o PDF, os envios pendentes e o acesso pelo portal. As cópias já distribuídas mantêm-se com os destinatários.</p>
        </section>
        <section v-else class="ds-card">
          <header class="space-y-1 p-4 sm:px-6">
            <h2 class="pl-d3">Campos a alterar</h2>
            <p class="text-sm text-[var(--pl-muted)]">A identificação da amostra, os resultados e a assinatura original ficam preservados.</p>
          </header>
          <div v-for="field in fieldDefinitions" :key="field.name" class="space-y-3 border-t border-[var(--pl-line)] p-4 sm:px-6">
            <label :for="'include-field-' + field.name" class="flex cursor-pointer items-start gap-3">
              <CheckboxInput :id="'include-field-' + field.name" :checked="field.name in form.fields" class="mt-1 shrink-0" @change="toggleField(field.name)" />
              <span class="min-w-0">
                <span class="block font-semibold">{{ field.label }}</span>
                <span class="mt-1 block whitespace-pre-wrap text-sm wrap-anywhere text-[var(--pl-muted)]">{{ certificate[field.name] || 'Sem valor registado' }}</span>
              </span>
            </label>
            <BaseTextarea v-if="field.name in form.fields" v-model="form.fields[field.name]" :aria-label="'Novo valor de ' + field.label"
              :label="'Novo valor de ' + field.label" :maxlength="field.limit" :hint="field.hint" :error="form.errors['fields.' + field.name]" />
          </div>
        </section>
        <div v-if="form.hasErrors" class="ds-field-error" role="alert">
          <p v-for="(error, key) in form.errors" :key="key">{{ error }}</p>
          <Link v-if="form.errors.context_lab_id || form.errors.expected_version" :href="returnUrl" class="underline">Ver versão em vigor</Link>
        </div>
      </div>

      <aside class="ds-card space-y-4 p-4 sm:p-5">
        <h2 class="flex items-center gap-2 font-semibold"><FileCheck2 class="size-5" aria-hidden="true" />Antes de confirmar</h2>
        <ol class="space-y-3 text-sm">
          <li v-for="(step, index) in workflowSteps" :key="step.label" class="flex items-center gap-3">
            <span class="grid size-6 place-items-center border border-[var(--pl-line)] text-xs" :class="{ 'bg-[var(--pl-ok)] text-[var(--pl-bg)]': step.done }">
              <Check v-if="step.done" class="size-4" aria-label="Concluído" />
              <template v-else>{{ index + 1 }}</template>
            </span>
            {{ step.label }}
          </li>
        </ol>
        <div class="space-y-2 border-t border-[var(--pl-line)] pt-4 text-sm">
          <p class="flex items-center gap-2 font-semibold"><ShieldCheck class="size-4" aria-hidden="true" />Responsável pela revisão</p>
          <p class="wrap-anywhere">{{ actor.name }}</p>
          <p class="text-[var(--pl-muted)]">Ao confirmar, regista a revisão em seu nome. A versão anterior permanece no histórico.</p>
        </div>
      </aside>
      <NextStepBar>
        {{ form.hasErrors ? Object.values(form.errors)[0] : workflowSteps.filter(step => step.done).length + ' de 3 etapas concluídas' }}
        <template #actions>
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="form.isDirty ? discard = true : router.visit(returnUrl)">Cancelar</button>
          <button class="ds-button" :class="withdrawal ? 'ds-button-danger' : 'ds-button-primary'" type="submit" :disabled="form.processing">
            {{ form.processing ? 'A registar…' : withdrawal ? 'Confirmar retirada' : 'Confirmar revisão' }}
          </button>
        </template>
      </NextStepBar>
    </form>
    <ConfirmDialog v-if="discard" title="Descartar alterações?" description="As alterações desta revisão ainda não foram guardadas."
      confirm="Descartar" cancel="Continuar a editar" @canceled="discard = false" @close="discard = false" @confirmed="router.visit(returnUrl)" />
  </div>
</template>
