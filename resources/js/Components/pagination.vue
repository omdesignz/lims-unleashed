<template>
  <nav class="ds-pagination flex min-w-0 flex-wrap items-center justify-between gap-3 p-4" :aria-label="$t('gestlab.pagination.label')">
    <p class="flex flex-wrap items-baseline gap-2 text-[var(--pl-muted)]" role="status">
      <template v-if="last_page > 1 && from != null">
        <span class="pl-num text-[var(--pl-fg)]">{{ from === to ? from : from + '–' + to }}</span>
        {{ $t('gestlab.pagination.of') }}
      </template>
      <span class="pl-num text-[var(--pl-fg)]">{{ total }}</span>
      {{ total === 1 ? $t('gestlab.pagination.record') : $t('gestlab.pagination.records') }}
    </p>

    <div v-if="last_page > 1" class="pl-pager">
      <button type="button" :disabled="current_page <= 1" :aria-label="$t('Previous')" @click="loadPage(current_page - 1)">
        <ChevronLeftIcon aria-hidden="true" /><span>{{ $t('Previous') }}</span>
      </button>
      <template v-for="(page, index) in pages" :key="`${page}-${index}`">
        <span v-if="page === null" class="pl-page-number" aria-hidden="true">…</span>
        <span v-else-if="page === current_page" class="pl-page-number" aria-current="page">{{ page }}</span>
        <button v-else type="button" class="pl-page-number" :aria-label="$t('gestlab.pagination.page') + ' ' + page"
          @click="loadPage(page)">{{ page }}</button>
      </template>
      <label class="pl-page-jump">
        <BaseInput v-model.number="target" data-bare :aria-label="$t('gestlab.pagination.page')" type="number" min="1" step="1"
          :max="last_page" inputmode="numeric" @focus="$event.target.select()" @keydown.enter.stop.prevent="loadPage(target)"
          @keydown.esc.stop="target = current_page" />
        <span>/ {{ last_page }}</span>
      </label>
      <button type="button" class="pl-page-jump" :disabled="!canGo(target)"
        :aria-label="$t('gestlab.pagination.go')" @click="loadPage(target)">
        <CornerDownLeft aria-hidden="true" />
      </button>
      <button type="button" :disabled="current_page >= last_page" :aria-label="$t('Next')" @click="loadPage(current_page + 1)">
        <span>{{ $t('Next') }}</span><ChevronRightIcon aria-hidden="true" />
      </button>
    </div>
  </nav>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { ChevronLeft as ChevronLeftIcon, ChevronRight as ChevronRightIcon, CornerDownLeft } from '@lucide/vue'

const props = defineProps({
  links: Array,
  preserveState: Boolean,
  total: Number,
  from: Number,
  to: Number,
  last_page: Number,
  current_page: Number,
})

const location = usePage()
const target = ref(props.current_page)
const canGo = page => Number.isInteger(page) && page >= 1 && page <= props.last_page && page !== props.current_page
watch(() => props.current_page, current => { target.value = current })

const loadPage = (page) => {
  if (!canGo(page)) return
  router.get(location.url, { page }, {
    preserveScroll: true,
    preserveState: Boolean(props.preserveState),
    replace: true,
  })
}

// First, last and the pages around the current one; gaps collapse to an ellipsis.
const pages = computed(() => {
  const last = props.last_page ?? 1
  const current = props.current_page ?? 1
  const wanted = [...new Set([1, current - 1, current, current + 1, last])].filter((page) => page >= 1 && page <= last).sort((a, b) => a - b)

  return wanted.flatMap((page, index) => (index && page - wanted[index - 1] > 1 ? [null, page] : [page]))
})
</script>
