<script setup>
import BaseInput from '@/Components/base/BaseInput.vue'
import { channels } from '@/Support/environment.mjs'

const props = defineProps({ form: { type: Object, required: true } })
</script>

<template>
  <div class="grid min-w-0 gap-3">
    <p class="pl-muted text-sm">Pode indicar apenas o mínimo ou o máximo. Os dois extremos estão incluídos no intervalo.</p>
    <div v-for="field in channels" :key="field.key" class="grid min-w-0 grid-cols-2 items-start gap-x-3 gap-y-1">
      <span class="col-span-2 text-sm font-medium">{{ field.label }} <span class="pl-muted">· {{ field.unit }}</span></span>
      <BaseInput v-model="props.form[field.min]" :label="'Mínimo de ' + field.label.toLowerCase()" inputmode="decimal"
        :error="form.errors[field.min]" autocomplete="off" placeholder="Mínimo" />
      <BaseInput v-model="props.form[field.max]" :label="'Máximo de ' + field.label.toLowerCase()" inputmode="decimal"
        :error="form.errors[field.max]" autocomplete="off" placeholder="Máximo" />
    </div>
  </div>
</template>
