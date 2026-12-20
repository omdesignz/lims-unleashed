<script setup>
import { computed, ref } from 'vue'
import { useHttp } from '@inertiajs/vue3'
import SlideOver from '@/Components/slide-over.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConnectionGuide from './ConnectionGuide.vue'
import { validityLabel } from '@/Support/agents.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  address: { type: String, required: true },
  labId: { type: Number, required: true },
  validity: { type: Array, required: true },
})
const emit = defineEmits(['closed', 'created'])
const form = useHttp({ name: '', writes: false, days: 90 })
// The key lives here and nowhere else: closing the panel is the end of it.
const granted = ref(null)
const failed = ref('')
const problems = computed(() => [form.errors.context_lab_id, failed.value].filter(Boolean))

async function submit() {
  failed.value = ''
  form.transform(data => ({ ...data, context_lab_id: props.labId }))
  const answer = await form.post(route('agents.store')).catch(() => null)
  if (answer?.key) {
    granted.value = answer
    emit('created')
  } else if (!form.hasErrors) {
    failed.value = 'Não foi possível criar o acesso. Tente de novo.'
  }
}
</script>

<template>
  <FormPanel v-if="!granted" :form="form" title="Dar acesso a um agente" save="Criar acesso" :general="[]" @submit="submit" @closed="emit('closed')">
    <div v-if="problems.length" role="alert" class="pl-banner pl-banner-bad text-sm"><p v-for="problem in problems" :key="problem">{{ problem }}</p></div>
    <BaseInput v-model="form.name" label="Nome" placeholder="Ex.: Claude no portátil da Ana" maxlength="60" required :error="form.errors.name" />
    <div>
      <p class="ds-field-label mb-2">O que pode fazer</p>
      <div class="pl-segmented" role="group" aria-label="O que pode fazer"><button type="button" :aria-pressed="!form.writes" @click="form.writes = false">Só ler</button><button type="button" :aria-pressed="form.writes" @click="form.writes = true">Ler e registar</button></div>
      <p class="mt-2 text-sm text-[var(--pl-muted)]">{{ form.writes ? 'Lê e cria registos em seu nome, com as suas permissões.' : 'Vê o que a sua conta vê. Não grava nada.' }}</p>
    </div>
    <div>
      <p class="ds-field-label mb-2">Válido por</p>
      <div class="pl-segmented" role="group" aria-label="Válido por"><button v-for="days in validity" :key="days" type="button" :aria-pressed="form.days === days" @click="form.days = days">{{ validityLabel(days) }}</button></div>
      <p v-if="form.errors.days" class="ds-field-error" role="alert">{{ form.errors.days }}</p>
    </div>
  </FormPanel>
  <SlideOver v-else :title="granted.name" :description="`Válido até ${formatDate(granted.expires_at)}`" size="narrow" @closed="emit('closed')">
    <template #content>
      <div class="grid gap-5 px-6 py-5">
        <div class="pl-banner pl-banner-warn text-sm" role="status"><p>Copie a chave agora. Depois de fechar, já não a pode ver.</p></div>
        <ConnectionGuide :address="address" :access-key="granted.key" />
      </div>
    </template>
    <template #action_buttons><div class="flex justify-end"><button type="button" class="ds-button ds-button-primary" @click="emit('closed')">Já copiei</button></div></template>
  </SlideOver>
</template>
