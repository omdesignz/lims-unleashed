<script setup>
import { computed, watch } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { asFigure, deltaLabel, figure, meetsTarget, targetLabel } from '@/Support/improvements.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ item: { type: Object, required: true }, form: { type: Object, required: true } })
const { item, form } = props
const period = computed(() => item.confirmations.find(row => row.period_start === form.confirmation_start))
const result = computed(() => item.objective_id ? period.value?.metric.value : asFigure(form.result))
const met = computed(() => meetsTarget(item, result.value))
const canConfirm = computed(() => met.value === true && !item.blocked)
watch(canConfirm, allowed => {
  if (!allowed && form.outcome === 'effective') form.outcome = ''
})
watch(result, () => form.clearErrors('result', 'confirmation_start', 'confirmation_revision', 'outcome'))
</script>

<template>
  <div class="grid min-w-0 gap-5">
    <div class="grid min-w-0 gap-2 text-sm wrap-anywhere">
      <h3 class="font-semibold">{{ item.indicator }}</h3>
      <p>Valor inicial <strong class="pl-num">{{ figure(item.baseline, item.unit) }}</strong> · Meta <strong class="pl-num">{{ targetLabel(item) }}</strong></p>
      <p class="whitespace-pre-line">{{ item.method }}</p>
      <p class="ds-field-hint">{{ item.done }} {{ item.done === 1 ? 'acção concluída' : 'acções concluídas' }} · {{ formatDate(item.implemented_at) }}</p>
    </div>
    <div v-if="item.outdated" class="pl-banner pl-banner-bad text-sm">
      A conclusão anterior usou {{ figure(item.result, item.unit) }}. As evidências mudaram. Verifique o resultado actual antes de decidir.
    </div>
    <BaseSelect v-if="item.objective_id" v-model="form.confirmation_start" label="Medição após a execução" required :error="form.errors.confirmation_start">
      <option v-for="row in item.confirmations" :key="row.period_start" :value="row.period_start">
        {{ formatDate(row.metric.from) }} – {{ formatDate(row.metric.end) }} · {{ figure(row.metric.value, row.metric.unit) }}
      </option>
    </BaseSelect>
    <BaseInput v-else v-model="form.result" :label="'Resultado após a execução (' + item.unit + ')'" required inputmode="decimal" :error="form.errors.result" />
    <div aria-live="polite" class="grid min-w-0 gap-1 text-sm">
      <p v-if="period" class="ds-field-hint">Este período ficará ligado à melhoria como evidência da verificação.</p>
      <p v-if="period?.metric.detail">Base da medição · {{ period.metric.detail }}</p>
      <p v-if="met !== null" class="font-medium" :class="met ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-bad)]'">
        {{ met ? 'Meta atingida' : 'Meta por atingir' }} · {{ deltaLabel(item, result) }}
      </p>
      <p v-if="item.blocked" class="text-[var(--pl-bad)]">Há condições por cumprir. Só pode devolver o plano para revisão.</p>
    </div>
    <fieldset class="grid min-w-0 gap-3">
      <legend class="pl-k mb-2">Conclusão</legend>
      <label class="pl-choice" :class="{ 'opacity-65': !canConfirm }">
        <RadioInput v-model="form.outcome" name="outcome" value="effective" :disabled="!canConfirm" required />
        <span><strong>Confirmar eficácia</strong><small>Requer o cumprimento da meta e de todas as condições do plano.</small></span>
      </label>
      <label class="pl-choice">
        <RadioInput v-model="form.outcome" name="outcome" value="ineffective" required />
        <span><strong>Devolver para revisão</strong><small>A melhoria volta à equipa para um novo ciclo. As acções e medições anteriores ficam no histórico.</small></span>
      </label>
      <p v-if="form.errors.outcome" role="alert" class="ds-field-error">{{ form.errors.outcome }}</p>
    </fieldset>
    <BaseTextarea v-model="form.note" label="Evidência e fundamento da decisão" required :rows="3" maxlength="4000" :error="form.errors.note"
      placeholder="Que dados consultou e por que sustentam esta conclusão?" />
    <BaseTextarea v-model="form.next_steps" :label="form.outcome === 'effective' ? 'Como manter a melhoria?' : form.outcome === 'ineffective' ? 'O que deve mudar no próximo ciclo?' : 'Passos seguintes'"
      required :rows="3" maxlength="4000" :error="form.errors.next_steps" />
  </div>
</template>
