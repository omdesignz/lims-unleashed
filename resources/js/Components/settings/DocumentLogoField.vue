<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Image, Trash2, Upload } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'

const props = defineProps({ logoUrl: String, canEdit: Boolean, revision: { type: String, required: true } })
const emit = defineEmits(['busy'])
const form = useForm({ logo: null, settings_revision: '' })
const preview = ref('')
const removing = ref(false)

function close() {
  if (preview.value) URL.revokeObjectURL(preview.value)
  preview.value = ''
  removing.value = false
  form.logo = null
}
onBeforeUnmount(close)

function choose(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file || form.processing) return
  form.clearErrors()
  if (file.size > 1024 * 1024 || !['image/png', 'image/jpeg'].includes(file.type)) {
    form.setError('logo', 'Seleccione uma imagem PNG ou JPEG até 1 MB.')
    return
  }
  form.logo = file
  preview.value = URL.createObjectURL(file)
}

function apply() {
  if (!props.canEdit || form.processing) return
  form.settings_revision = props.revision
  form.clearErrors()
  const options = {
    preserveScroll: true,
    onStart: () => emit('busy', true),
    onNetworkError: () => { form.setError('logo', 'A ligação foi interrompida. Confira o logótipo antes de repetir.'); return false },
    onHttpException: () => { form.setError('logo', 'Não foi possível confirmar a alteração. Recarregue a página.'); return false },
    onFinish: () => {
      close()
      emit('busy', false)
    },
  }
  if (removing.value) form.delete(route('generalsettings.document-logo.destroy'), options)
  else form.post(route('generalsettings.document-logo.update'), options)
}
</script>

<template>
  <div class="grid gap-4 sm:grid-cols-[12rem_minmax(0,1fr)] sm:items-start">
    <div class="flex h-24 items-center justify-center border border-[var(--pl-line)] bg-[var(--paper)] p-3">
      <img v-if="logoUrl" :src="logoUrl" alt="Logótipo dos documentos" class="max-h-full max-w-full object-contain" />
      <Image v-else class="size-6 text-[var(--pl-muted)]" aria-hidden="true" />
    </div>
    <div class="grid content-start gap-2">
      <p class="text-sm font-semibold">{{ logoUrl ? 'Logótipo no cabeçalho dos documentos PDF' : 'Sem logótipo próprio nos documentos' }}</p>
      <p class="ds-field-hint">PNG ou JPEG até 1 MB, com pelo menos 32 × 32 px. A imagem é ajustada a 38 × 18 mm.</p>
      <div v-if="canEdit" class="flex flex-wrap gap-2">
        <label class="ds-button ds-button-secondary cursor-pointer focus-within:outline-2 focus-within:outline-offset-2">
          <Upload class="size-4" aria-hidden="true" />
          {{ logoUrl ? 'Substituir logótipo' : 'Carregar logótipo' }}
          <FileInput accept="image/png,image/jpeg" class="sr-only" :disabled="form.processing" @change="choose" />
        </label>
        <button v-if="logoUrl" type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="removing = true">
          <Trash2 class="size-4" aria-hidden="true" />Remover logótipo
        </button>
      </div>
      <p v-if="form.hasErrors" class="ds-field-error" role="alert">{{ Object.values(form.errors)[0] }}</p>
    </div>
    <ConfirmDialog v-if="preview || removing" :title="removing ? 'Remover o logótipo?' : 'Usar este logótipo?'"
      description="A alteração aplica-se a todos os documentos gerados a partir de agora."
      :confirm="form.processing ? 'A guardar…' : removing ? 'Remover' : 'Usar logótipo'" :variant="removing ? 'warning' : 'question'"
      :disabled="form.processing" keep-open-on-confirm @confirmed="apply" @canceled="close">
      <div class="flex h-32 justify-center border border-[var(--pl-line)] bg-[var(--paper)] p-4">
        <img :src="preview || logoUrl" :alt="removing ? 'Logótipo actual' : 'Pré-visualização do logótipo'" class="max-h-full max-w-full object-contain" />
      </div>
    </ConfirmDialog>
  </div>
</template>
