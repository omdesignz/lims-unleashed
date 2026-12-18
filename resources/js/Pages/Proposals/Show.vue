<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, FileDown } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import { formatCurrency, formatDate, formatQuantity } from '@/Utils/presentation.mjs'

const props = defineProps({
  record: { type: Object, required: true },
  charts: { type: Object, required: true },
})

const proposal = computed(() => props.record.data)
const state = computed(() => ({
  CANCELLED: ['Cancelada', 'done'], PENDING: ['Pendente', 'neutral'], REVISED: ['Revista', 'wait'],
  SENT: ['Enviada', 'run'], VIEWED: ['Vista', 'run'],
  ACCEPTED: ['Aceite', 'ok'], REJECTED: ['Rejeitada', 'bad'], EXPIRED: ['Expirada', 'done'],
}[proposal.value.status] ?? [proposal.value.status, 'neutral']))
const facts = computed(() => [
  ['Cliente', proposal.value.customer],
  ['Armazém', proposal.value.warehouse],
  ['Local do serviço', proposal.value.service_location],
  ['Responsável', proposal.value.user],
  ['Criada em', formatDate(proposal.value.created_at)],
  ['Válida até', formatDate(proposal.value.expiry_date)],
  ['Modelo', proposal.value.template],
  ['Facturada', proposal.value.converted_to_invoice ? 'Sim' : 'Não'],
  ['Retenção', proposal.value.withhold_tax ? 'Sim' : 'Não'],
])
</script>

<template>
  <div class="pl-page" data-template="dossier">
    <PageHeader :title="proposal.proposal_no" :lede="proposal.customer || ''"
      :trail="[{ title: 'Propostas', url: route('proposals.index') }, { title: 'Resumo' }]">
      <template #badges><StatusChip :tone="state[1]">{{ state[0] }}</StatusChip></template>
      <template #actions>
        <a :href="proposal.links.pdf_path" target="_blank" rel="noopener" class="ds-button ds-button-secondary">
          <FileDown class="size-4" aria-hidden="true" /> Ver PDF <span class="sr-only">(abre noutra janela)</span>
        </a>
        <Link :href="route('vap-proposals.show', proposal.id)" class="ds-button ds-button-primary">
          Abrir dossier <ArrowUpRight class="size-4" aria-hidden="true" />
        </Link>
      </template>
    </PageHeader>

    <dl class="pl-cells mb-8">
      <div v-for="(label, index) in charts.workflow_summary.labels" :key="label" class="pl-cell">
        <dt class="pl-k pl-muted">{{ label }}</dt>
        <dd class="pl-cell-value">{{ charts.workflow_summary.series[index] }}</dd>
      </div>
    </dl>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 gap-6">
        <section class="pl-panel min-w-0" aria-labelledby="services">
          <div class="pl-panel-head">
            <h2 id="services" class="pl-k">Serviços</h2>
            <span class="pl-num text-xl font-semibold">{{ formatCurrency(proposal.total) }}</span>
          </div>
          <DataTable v-if="proposal.items.length">
            <thead>
              <tr>
                <th scope="col">Descrição</th>
                <th scope="col" class="text-right">Quantidade</th>
                <th scope="col" class="text-right">Preço unitário</th>
                <th scope="col" class="text-right">Subtotal</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in proposal.items" :key="item.id">
                <td class="whitespace-normal">
                  <span class="font-medium">{{ item.item_description }}</span>
                  <span v-if="item.obs" class="mt-1 block text-xs text-[var(--pl-muted)]">{{ item.obs }}</span>
                </td>
                <td class="pl-num text-right">{{ formatQuantity(item.qty) }} {{ item.unit?.code }}</td>
                <td class="pl-num text-right">{{ formatCurrency(item.unit_price) }}</td>
                <td class="pl-num text-right">{{ formatCurrency(item.total) }}</td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem serviços registados.</p>
          <dl class="pl-facts border-t border-[var(--pl-line)]">
            <div v-for="(label, index) in charts.financial_breakdown.labels" :key="label" class="pl-fact">
              <dt>{{ label }}</dt>
              <dd class="pl-num text-right">{{ formatCurrency(charts.financial_breakdown.series[index]) }}</dd>
            </div>
          </dl>
        </section>
        <section v-if="proposal.items.length" class="pl-panel min-w-0" aria-labelledby="adjustments">
          <div class="pl-panel-head"><h2 id="adjustments" class="pl-k">Ajustes por serviço</h2></div>
          <div class="min-w-0 p-4">
            <p class="text-sm text-[var(--pl-muted)]">Um serviço pode ter mais de um ajuste.</p>
            <PlanoChart kind="bar" label="Serviços por tipo de ajuste" :height="208" :categories="charts.item_composition.labels"
              :series="[{ name: 'Serviços', data: charts.item_composition.series }]" />
          </div>
        </section>
      </div>
      <aside class="pl-panel min-w-0">
        <div class="flex items-center justify-between gap-4 border-b border-[var(--pl-line)] p-4">
          <h2 class="pl-k">Identificação da proposta</h2>
          <img :src="proposal.qr" alt="Código QR da proposta" class="aspect-square h-16 w-16 shrink-0 object-contain" />
        </div>
        <dl class="pl-facts">
          <div v-for="[label, value] in facts" :key="label" class="pl-fact">
            <dt>{{ label }}</dt>
            <dd>{{ value || '—' }}</dd>
          </div>
        </dl>
        <div v-if="proposal.obs" class="space-y-2 border-t border-[var(--pl-line)] p-4">
          <h3 class="pl-k pl-muted">Observações</h3>
          <p class="whitespace-pre-wrap break-words text-sm">{{ proposal.obs }}</p>
        </div>
      </aside>
    </div>
  </div>
</template>
