<script setup>
import { computed } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Download, Images, Search, Upload } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Pagination from '@/Components/pagination.vue'

const props = defineProps({
  record: { type: Object, required: true },
  fileTypes: { type: Array, required: true },
  months: { type: Array, required: true },
  query: { type: Object, required: true },
})

const filters = useForm({ term: props.query.term ?? '', fileType: props.query.fileType ?? '', month: props.query.month ?? '' })
const filtered = computed(() => Object.values(props.query).some(Boolean))
const size = new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1, style: 'unit', unit: 'kilobyte' })

function search() {
  filters.transform(data => Object.fromEntries(Object.entries(data).filter(([, value]) => value !== '')))
    .get(route('media.index'), { preserveScroll: true, preserveState: true, replace: true })
}
</script>

<template>
  <div class="pl-page">
    <PageHeader title="Biblioteca de ficheiros" lede="Consulte os ficheiros guardados e as imagens disponíveis para os modelos de documentos.">
      <template #actions>
        <Link :href="route('media.create')" class="ds-button ds-button-primary"><Upload aria-hidden="true" />Carregar imagens</Link>
      </template>
    </PageHeader>
    <section class="pl-panel" aria-label="Ficheiros" :aria-busy="filters.processing">
      <form role="search" class="grid items-end gap-3 p-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)_auto]" @submit.prevent="search">
        <BaseInput v-model="filters.term" label="Nome do ficheiro" type="search" placeholder="Pesquisar por nome" maxlength="255" :error="filters.errors.term">
          <template #leading><Search aria-hidden="true" /></template>
        </BaseInput>
        <BaseSelect v-model="filters.fileType" label="Tipo" :options="[{ value: '', label: 'Todos os tipos' }, ...fileTypes]" :error="filters.errors.fileType" />
        <BaseSelect v-model="filters.month" label="Data" :options="[{ value: '', label: 'Todos os meses' }, ...months]" :error="filters.errors.month" />
        <button type="submit" class="ds-button ds-button-secondary" :disabled="filters.processing">Procurar</button>
      </form>
      <div v-if="filtered" class="flex items-center justify-between gap-4 px-4 pb-4 text-sm">
        <span role="status">{{ record.meta.total }} {{ record.meta.total === 1 ? 'ficheiro' : 'ficheiros' }}</span>
        <Link class="ds-link" :href="route('media.index')">Limpar filtros</Link>
      </div>
      <div v-if="record.data.length" class="overflow-x-auto">
        <DataTable aria-label="Ficheiros guardados">
          <thead>
            <tr><th scope="col">Ficheiro</th><th scope="col">Autor</th><th scope="col">Data</th><th scope="col" class="text-right">Tamanho</th><th scope="col" class="text-right">Acção</th></tr>
          </thead>
          <tbody>
            <tr v-for="item in record.data" :key="item.id">
              <td>
                <div class="flex min-w-0 items-center gap-3">
                  <img class="size-12 shrink-0 border border-[var(--pl-line)] object-contain" width="48" height="48" :src="item.preview_url" alt="" loading="lazy" />
                  <div class="min-w-0 wrap-anywhere">
                    <strong class="block">{{ item.name }}</strong>
                    <span class="text-xs text-[var(--pl-muted)]">{{ item.mime_type }}</span>
                  </div>
                </div>
              </td>
              <td class="wrap-anywhere">{{ item.author.name || 'Sem autor' }}</td>
              <td class="pl-num">{{ item.created_at || 'Sem data' }}</td>
              <td class="pl-num text-right">{{ size.format(item.size / 1024) }}</td>
              <td class="text-right"><a :href="item.url" class="ds-button ds-button-ghost" :aria-label="'Transferir ' + item.name"><Download aria-hidden="true" />Transferir</a></td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <div v-else class="grid justify-items-start gap-2 border-t border-[var(--pl-line)] p-6" role="status">
        <Images class="size-6 text-[var(--pl-muted)]" aria-hidden="true" />
        <h2 class="text-base font-semibold">{{ filtered ? 'Nenhum ficheiro encontrado' : 'A biblioteca está vazia' }}</h2>
        <p class="text-sm text-[var(--pl-muted)]">{{ filtered ? 'Reveja o nome ou limpe os filtros para consultar a biblioteca.' : 'Seleccione «Carregar imagens» para adicionar o primeiro logótipo ou ilustração.' }}</p>
      </div>
      <Pagination v-if="record.meta.last_page > 1" v-bind="record.meta" />
    </section>
  </div>
</template>
