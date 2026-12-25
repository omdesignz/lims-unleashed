<script setup>
import { onUnmounted, ref } from 'vue'
import { Link, useHttp } from '@inertiajs/vue3'
import { ArrowUpRight, ChevronDown } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ objective: { type: Object, required: true }, period: { type: Object, required: true } })
const request = useHttp({})
const expanded = ref(false)
const failed = ref(false)
const current = ref(null)
const id = 'deadline-list-' + props.period.start

async function load(page) {
  failed.value = false
  try {
    current.value = await request.get(route('quality-objectives.deadlines', { objective: props.objective.id, start: props.period.start, page }))
  } catch {
    failed.value = true
  }
}
function toggle() {
  expanded.value = !expanded.value
  if (expanded.value && !request.processing) load(1)
}
onUnmounted(() => request.cancel())
</script>

<template>
  <div class="grid min-w-0 gap-2">
    <button type="button" class="ds-link inline-flex items-center gap-1.5 justify-self-start" :aria-expanded="expanded" :aria-controls="expanded ? id : undefined" @click="toggle">
      Prazos do período <ChevronDown class="size-4" :class="{ 'rotate-180': expanded }" aria-hidden="true" />
    </button>
    <div v-if="expanded" :id="id" class="grid gap-3" :aria-busy="request.processing">
      <p v-if="request.processing" role="status" class="text-xs text-[var(--pl-muted)]">A consultar os registos…</p>
      <p v-else-if="failed" role="alert">Não foi possível consultar os prazos. <button type="button" class="ds-link" @click="load(1)">Tentar de novo</button></p>
      <template v-else-if="current?.rows?.length">
        <p class="text-xs text-[var(--pl-muted)]">Registos actuais por data limite. As pendências e as conclusões fora do prazo aparecem primeiro.</p>
        <ol class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
          <li v-for="item in current.rows" :key="item.id" class="grid min-w-0 gap-1.5 py-3">
            <Link v-if="item.url" :href="item.url" class="ds-link justify-self-start">{{ item.reference }} · {{ item.title }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
            <p v-else>{{ item.reference }} · {{ item.title }} · Arquivado</p>
            <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs">
              <strong :class="item.on_time ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-bad)]'">{{ !item.completed ? 'Pendente' : item.on_time ? 'No prazo' : 'Fora do prazo' }}</strong>
              <span>Prazo · {{ formatDate(item.due, item.timed) }}</span>
              <span v-if="item.completed">Conclusão · {{ formatDate(item.completed, item.timed) }}</span>
            </div>
          </li>
        </ol>
        <div v-if="current.more || current.page > 1" class="flex items-center justify-between gap-3 text-xs">
          <button type="button" class="ds-link enabled:cursor-pointer disabled:opacity-50" :disabled="current.page === 1" @click="load(current.page - 1)">Anterior</button>
          <span role="status">Página {{ current.page }}</span>
          <button type="button" class="ds-link enabled:cursor-pointer disabled:opacity-50" :disabled="!current.more" @click="load(current.page + 1)">Seguinte</button>
        </div>
      </template>
      <p v-else-if="current">Sem prazos registados neste período.</p>
    </div>
  </div>
</template>
