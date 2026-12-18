<script setup>
import BaseInput from '@/Components/base/BaseInput.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { Head, useForm } from '@inertiajs/vue3'

defineOptions({ layout: Layout })

const props = defineProps({
  preferences: { type: Array, required: true },
})

const channels = [
  { key: 'database_enabled', label: 'Caixa de entrada' },
  { key: 'broadcast_enabled', label: 'Tempo real' },
  { key: 'mail_enabled', label: 'Email' },
]

const form = useForm({
  preferences: props.preferences.map(({ label, description, ...settings }) => ({
    ...settings,
    quiet_hours_start: settings.quiet_hours_start ?? '',
    quiet_hours_end: settings.quiet_hours_end ?? '',
  })),
})

function save() {
  if (!form.isDirty || form.processing) return

  form.put(route('notification-preferences.update'), {
    preserveScroll: true,
    onSuccess: () => form.defaults(),
    onError: () => document.querySelector('[aria-invalid="true"]')?.focus(),
  })
}
</script>

<template>
  <div class="pl-page w-full space-y-5">
    <Head title="Preferências de notificações" />
    <PageHeader
      :trail="[{ title: 'Conta e segurança', url: route('security') }, { title: 'Notificações' }]"
      title="Notificações"
      lede="Escolha os canais por área e as horas de silêncio. Os alertas urgentes chegam sempre, mesmo durante o silêncio."
    />

    <form @submit.prevent="save">
      <p v-if="form.hasErrors" role="alert" class="ds-field-error mb-4">{{ Object.values(form.errors)[0] }}</p>
      <div class="ds-panel divide-y divide-[var(--ds-border)]">
        <fieldset
          v-for="(preference, index) in form.preferences"
          :key="preference.category"
          :disabled="form.processing"
          :aria-labelledby="`area-${preference.category}`"
          class="grid min-w-0 items-center gap-3 p-4 sm:grid-cols-2 sm:gap-5 xl:grid-cols-[minmax(14rem,1fr)_19rem_19rem]"
        >
          <div class="sm:col-span-2 xl:col-span-1">
            <h2 :id="`area-${preference.category}`" class="text-sm font-bold text-[var(--ds-text)]">{{ preferences[index].label }}</h2>
            <p class="mt-1 text-xs leading-5 text-[var(--ds-text-muted)]">{{ preferences[index].description }}</p>
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2">
            <label
              v-for="channel in channels"
              :key="channel.key"
              class="flex min-h-12 cursor-pointer items-center gap-2 text-xs font-semibold"
            >
              <CheckboxInput v-model="preference[channel.key]" :aria-label="`${channel.label} · ${preferences[index].label}`" />
              {{ channel.label }}
            </label>
          </div>

          <div class="grid min-w-0 grid-cols-2 items-start gap-3">
            <BaseInput
              v-model="preference.quiet_hours_start"
              type="time"
              label="Silêncio das"
              :error="form.errors[`preferences.${index}.quiet_hours_start`]"
            />
            <BaseInput
              v-model="preference.quiet_hours_end"
              type="time"
              label="Até às"
              :error="form.errors[`preferences.${index}.quiet_hours_end`]"
            />
          </div>
        </fieldset>
      </div>

      <NextStepBar label="Notificações">
        <span role="status">{{ form.isDirty ? 'Alterações por guardar' : form.recentlySuccessful ? 'Preferências guardadas' : 'Sem alterações' }}</span>
        <template #actions>
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing || !form.isDirty" @click="form.resetAndClearErrors()">Repor</button>
          <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !form.isDirty">
            {{ form.processing ? 'A guardar…' : 'Guardar preferências' }}
          </button>
        </template>
      </NextStepBar>
    </form>
  </div>
</template>
