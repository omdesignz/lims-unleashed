<script setup>
import SlideOver from '@/Components/slide-over.vue'
import { useForm } from '@inertiajs/vue3'

const emit = defineEmits(['close'])
const form = useForm({ email: '' })
function close() {
  if (form.processing) return
  emit('close')
}
function submit() {
  if (form.processing) return
  form.clearErrors()
  form.transform(({ email }) => ({ email })).post(route('users.membership.store'), {
    preserveScroll: true,
    onSuccess: () => { form.reset(); emit('close') },
    onNetworkError: () => {
      form.setError('request', 'Ligação interrompida. A adesão não foi confirmada; o email foi preservado.')
      return false
    },
    onHttpException: () => {
      form.setError('request', 'Não foi possível adicionar o membro. O email foi preservado.')
      return false
    },
    onCancel: () => form.setError('request', 'Adesão interrompida. O email foi preservado; a adesão não foi confirmada.'),
  })
}
</script>

<template>
  <SlideOver title="Adicionar membro" description="Adicione uma conta existente à equipa deste laboratório. Os dados pessoais, a palavra-passe e os acessos globais não serão alterados." :disabled="form.processing" @close="close">
    <template #content>
      <form id="laboratory-membership-form" class="space-y-4 px-6 py-5" :aria-busy="form.processing" @submit.prevent="submit">
        <p class="ds-copy text-sm">Peça ao membro que confirme o endereço electrónico e o copie da página Hoje. A adesão dá acesso ao guia do laboratório. As permissões são atribuídas em separado.</p>
        <label for="membership-email" class="ds-field-label">Correio electrónico verificado</label>
        <BaseInput id="membership-email" v-model="form.email" class="ds-field" type="email" autocomplete="off" required maxlength="255" :disabled="form.processing" :aria-invalid="Boolean(form.errors.email)" :aria-describedby="form.hasErrors ? 'membership-error' : undefined" />
        <p v-if="form.hasErrors" id="membership-error" role="alert" class="ds-field-error">{{ form.errors.email || form.errors.request }}</p>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-3">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="close">Cancelar</button>
        <button type="submit" form="laboratory-membership-form" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A adicionar…' : 'Adicionar membro' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
