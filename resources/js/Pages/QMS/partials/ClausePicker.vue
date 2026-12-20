<script setup>
import { computed } from 'vue'

/** Clauses of the standard to ask about; each one brings its questions. */
const props = defineProps({ modelValue: { type: Array, required: true }, clauses: { type: Array, required: true }, error: { type: String, default: '' } })
const emit = defineEmits(['update:modelValue'])
const total = computed(() => props.clauses.filter(item => props.modelValue.includes(item.clause)).reduce((sum, item) => sum + item.questions, 0))
const sections = computed(() => [['4', 'Requisitos gerais'], ['5', 'Estrutura'], ['6', 'Recursos'], ['7', 'Processos'], ['8', 'Sistema de gestão']]
  .map(([key, label]) => ({ key, label, items: props.clauses.filter(item => item.clause.split('.')[0] === key) })))
function section(items) {
  const own = items.map(item => item.clause)
  const all = own.every(clause => props.modelValue.includes(clause))
  emit('update:modelValue', all ? props.modelValue.filter(clause => !own.includes(clause)) : [...new Set([...props.modelValue, ...own])])
}
</script>

<template>
  <fieldset class="cp">
    <legend class="ds-field-label">Cláusulas a auditar</legend>
    <p class="text-sm text-[var(--pl-muted)]" role="status">{{ total ? `${total} questões para começar. Pode alterá-las depois.` : 'Cada cláusula traz as suas questões.' }}</p>
    <div v-for="group in sections" :key="group.key">
      <button type="button" class="cp-section" @click="section(group.items)">{{ group.key }} {{ group.label }}</button>
      <ul>
        <li v-for="item in group.items" :key="item.clause"><label><CheckboxInput :model-value="modelValue" :value="item.clause" class="ds-checkbox" @update:model-value="emit('update:modelValue', $event)" /><span class="pl-num">{{ item.clause }}</span> {{ item.subject }}</label></li>
      </ul>
    </div>
    <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
  </fieldset>
</template>

<style scoped>
.cp { display: grid; gap: 12px; }
.cp-section { width: 100%; border-bottom: 1px solid var(--pl-line-strong); padding: 6px 0; font-size: var(--type-body); font-weight: 600; text-align: left; }
.cp-section:hover { color: var(--pl-accent-text); }
ul { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 0 16px; }
label { display: flex; min-height: 36px; align-items: center; gap: 10px; font-size: var(--type-body); cursor: pointer; }
label .pl-num { min-width: 30px; color: var(--pl-muted); }
</style>
