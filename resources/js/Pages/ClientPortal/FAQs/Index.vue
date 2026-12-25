<script setup>
import Pagination from '@/Components/pagination.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'
import { Disclosure, DisclosureButton, DisclosurePanel } from '@headlessui/vue'
import { Link, router } from '@inertiajs/vue3'
import { ChevronDown, CircleHelp, MessageCircle, Search } from '@lucide/vue'
import { ref } from 'vue'

defineOptions({ layout: PortalLayout })

const props = defineProps({
  record: { type: Object, required: true },
  categories: { type: Array, required: true },
  query: { type: Object, required: true },
})

const search = ref(props.query.search ?? '')
const category = ref(props.query.category ?? '')
const searching = ref(false)

function applyFilters() {
  if (searching.value) return
  router.get(route('portal.faqs'), {
    search: search.value.trim() || undefined,
    category: category.value || undefined,
  }, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onStart: () => { searching.value = true },
    onFinish: () => { searching.value = false },
  })
}
</script>

<template>
  <div class="space-y-6">
    <PageHeader title="Perguntas frequentes" lede="Respostas sobre colheitas, análises, certificados, documentos e facturação.">
      <template #actions>
        <Link :href="route('portal.requests.index', { new: 1, service: 'general_support', title: query.search || 'Pedido de ajuda' })" class="ds-button ds-button-primary">
          <MessageCircle aria-hidden="true" />Pedir ajuda
        </Link>
      </template>
    </PageHeader>

    <section class="ds-card" :aria-busy="searching" aria-labelledby="faq-list">
      <form class="flex flex-col gap-4 border-b border-[var(--pl-line)] p-4 sm:flex-row sm:items-end sm:p-6" role="search" @submit.prevent="applyFilters">
        <div class="min-w-0 flex-1">
          <BaseInput v-model="search" type="search" label="Pesquisar" maxlength="255" placeholder="Perguntas e respostas">
            <template #leading><Search aria-hidden="true" /></template>
          </BaseInput>
        </div>
        <div v-if="categories.length || category" class="sm:w-56">
          <BaseSelect v-model="category" label="Categoria" :options="[{ value: '', label: 'Todas' }, ...categories]" />
        </div>
        <button type="submit" class="ds-button ds-button-secondary" :disabled="searching">Aplicar</button>
      </form>
      <header class="flex items-baseline justify-between gap-4 px-4 pt-6 sm:px-6">
        <h2 id="faq-list" class="text-base font-bold">Respostas</h2>
        <Link v-if="query.category || query.search" :href="route('portal.faqs')" class="ds-link text-sm">Limpar filtros</Link>
      </header>
      <div v-if="record.data.length" class="mt-2 divide-y divide-[var(--pl-line)]">
        <Disclosure v-for="faq in record.data" :key="faq.id" v-slot="{ open }" as="div">
          <h3>
            <DisclosureButton class="flex w-full items-center justify-between gap-4 px-4 py-4 text-left hover:bg-[var(--pl-layer)] sm:px-6">
              <span class="min-w-0 wrap-anywhere text-sm font-semibold">
                <span v-if="faq.category" class="mb-1 block text-xs font-medium text-[var(--pl-muted)]">{{ faq.category.name }}</span>
                {{ faq.description }}
              </span>
              <ChevronDown :class="['size-4 shrink-0 transition-transform', { 'rotate-180': open }]" aria-hidden="true" />
            </DisclosureButton>
          </h3>
          <DisclosurePanel class="space-y-4 bg-[var(--pl-layer)] p-4 text-sm leading-6 sm:px-6">
            <p v-for="answer in faq.answers" :key="answer.id" class="whitespace-pre-line wrap-anywhere">{{ answer.description }}</p>
            <p v-if="!faq.answers.length">Ainda não há uma resposta publicada. Seleccione «Pedir ajuda» para contactar a equipa.</p>
            <Link :href="route('portal.requests.index', { new: 1, service: 'general_support', title: faq.description.slice(0, 255) })" class="ds-link inline-flex min-h-11 items-center gap-2">
              <MessageCircle aria-hidden="true" class="size-4" />Perguntar à equipa sobre este tema
            </Link>
          </DisclosurePanel>
        </Disclosure>
      </div>
      <div v-else class="mx-4 mt-3 flex items-start gap-3 border-t border-[var(--pl-line)] py-6 sm:mx-6" role="status">
        <CircleHelp class="size-5 shrink-0" aria-hidden="true" />
        <div>
          <p class="font-semibold">Nenhuma pergunta encontrada</p>
          <p class="ds-copy mt-1 text-sm">{{ query.category || query.search ? 'Ajuste os filtros ou peça ajuda à equipa.' : 'Seleccione «Pedir ajuda» para enviar a sua pergunta.' }}</p>
        </div>
      </div>
      <Pagination v-if="record.meta.last_page > 1" v-bind="record.meta" />
    </section>
  </div>
</template>
