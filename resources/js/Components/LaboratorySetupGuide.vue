<script setup>
import { computed, nextTick, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ChevronDown, Check, ChevronRight } from '@lucide/vue'
import { usePermission } from '@/Composables/usePermissions'
import { laboratorySetupSteps } from '@/Support/laboratory-setup.mjs'

const props = defineProps({ coverage: Object, summary: Object })
const { hasPermission } = usePermission()
const steps = computed(() => laboratorySetupSteps(props.coverage, props.summary))
const selectedId = ref(steps.value.find(step => !step.recorded)?.id || steps.value[0].id)
const recordedCount = computed(() => steps.value.filter(step => step.recorded).length)

async function advance(step) {
  selectedId.value = step.id
  await nextTick()
  document.getElementById(`setup-${step.id}`)?.focus()
}
</script>

<template>
  <details class="ds-panel group">
    <summary class="flex min-h-16 cursor-pointer list-none items-center justify-between gap-3 p-4 hover:bg-[var(--ds-panel-subtle)]">
      <span class="flex flex-1 flex-wrap items-center justify-between gap-2">
        <span class="text-base font-semibold">Preparar o laboratório</span>
        <span class="flex items-center gap-3 text-sm text-[var(--ds-text-muted)]">
          <progress :value="recordedCount" :max="steps.length" aria-label="Cobertura dos registos iniciais" class="h-2 w-24 accent-primary-700" />
          {{ recordedCount }}/{{ steps.length }} com registos
        </span>
      </span>
      <ChevronDown class="size-5 shrink-0 group-open:rotate-180" aria-hidden="true" />
    </summary>
    <p class="border-t border-[var(--ds-border)] p-4 text-sm text-[var(--ds-text-muted)]">
      O guia mostra os registos existentes. Compete ao laboratório verificar a adequação técnica, validar os métodos e avaliar o ensaio piloto.
    </p>
    <ol class="divide-y divide-[var(--ds-border)]" aria-label="Passos de preparação">
      <li v-for="(step, index) in steps" :key="step.id">
        <button
          :id="`setup-${step.id}`"
          type="button"
          :aria-expanded="selectedId === step.id"
          :aria-controls="`tasks-${step.id}`"
          class="flex min-h-12 w-full items-center gap-3 px-4 py-3 text-left text-sm hover:bg-[var(--ds-panel-subtle)] aria-expanded:bg-[var(--ds-panel-subtle)]"
          @click="selectedId = selectedId === step.id ? null : step.id"
        >
          <span class="grid size-6 shrink-0 place-content-center border border-[var(--ds-border)] text-xs font-semibold">
            <template v-if="step.recorded"><Check class="size-4" aria-hidden="true" /><span class="sr-only">Com registos</span></template>
            <template v-else>{{ index + 1 }}</template>
          </span>
          <span class="flex flex-1 flex-wrap items-center justify-between gap-2">
            <span class="font-semibold">{{ step.title }}</span>
            <span class="text-xs text-[var(--ds-text-muted)]">{{ step.detail }}</span>
          </span>
          <ChevronRight :class="{ 'rotate-90': selectedId === step.id }" class="size-4 shrink-0" aria-hidden="true" />
        </button>
        <div v-show="selectedId === step.id" :id="`tasks-${step.id}`" class="space-y-4 p-4 sm:pl-12">
          <ul class="list-disc space-y-2 pl-5 text-sm leading-6 text-[var(--ds-text-muted)]">
            <li v-for="task in step.tasks" :key="task">{{ task }}</li>
          </ul>
          <div class="flex flex-wrap gap-3">
            <Link v-if="!step.permission || hasPermission(step.permission)" :href="route(step.route, step.params)" class="ds-button ds-button-primary">{{ step.action }}</Link>
            <p v-else class="ds-field-hint">Peça ao responsável do laboratório que complete este passo.</p>
            <button v-if="index < steps.length - 1" type="button" class="ds-button ds-button-secondary" @click="advance(steps[index + 1])">Passo seguinte</button>
          </div>
        </div>
      </li>
    </ol>
  </details>
</template>
