<script setup>
import { computed, ref, useId } from 'vue'
import { Link } from '@inertiajs/vue3'
import { FilePen, Link2 } from '@lucide/vue'
import DocumentDraft from '@/Components/DocumentDraft.vue'
import DocumentLinkForm from '@/Components/DocumentLinkForm.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ panel: { type: Object, default: null } })
const id = useId()
const editing = ref(null)
const drafting = ref(false)
const labels = { issued: 'Documento emitido', revised: 'Alteração em vigor', unchanged: 'Mantida sem alterações', withdrawn: 'Ligação retirada' }
const impediment = computed(() => ({
  audit_check: 'Responda ao pedido documental antes de concluir o seguimento.',
  non_conformity: 'Responda ao pedido documental antes de confirmar a eficácia ou encerrar o dossier.',
  improvement: 'Responda ao pedido documental antes de confirmar a eficácia ou decidir não prosseguir.',
})[props.panel?.source?.type])
const title = computed(() => props.panel?.source ? 'Documentos associados' : 'Registos da qualidade')
const name = row => props.panel.source ? [row.reference, row.name].filter(Boolean).join(' · ') : row.source.reference + ' · ' + row.source.name
const address = row => props.panel.source ? row.url : row.source.url
</script>

<template>
  <section v-if="panel && (panel.can_link || panel.entries.length || panel.blocked)" class="pl-panel min-w-0" :aria-labelledby="id">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 :id="id" class="pl-k">{{ title }}</h2>
      <div v-if="panel.can_link" class="flex flex-wrap gap-3">
        <button v-if="panel.source && panel.source.type !== 'audit'" type="button" class="ds-table-action" @click="drafting = true"><FilePen aria-hidden="true" /> Redigir</button>
        <button type="button" class="ds-table-action" @click="editing = { operation: 'link' }"><Link2 aria-hidden="true" /> Associar</button>
      </div>
    </header>
    <p v-if="panel.blocked && impediment" class="px-5 py-3 text-sm font-medium" role="status">{{ impediment }}<span v-if="!panel.entries.some(row => row.pending)"> Peça a quem gere a documentação que verifique as ligações restritas.</span></p>
    <p v-else-if="!panel.entries.length" class="pl-muted px-5 py-4 text-sm">{{ panel.source?.type === 'audit' ? 'Indique as revisões usadas como critérios da auditoria.' : panel.source ? 'Identifique o documento utilizado ou peça a revisão de um documento em vigor.' : 'Associe a ' + panel.document.revision + ' em vigor a uma auditoria, constatação, não conformidade ou melhoria.' }}</p>
    <ul v-if="panel.entries.length" class="text-sm">
      <li v-for="row in panel.entries" :key="row.id" class="grid min-w-0 gap-2 border-t border-[var(--pl-line)] px-5 py-4 wrap-anywhere">
        <div class="flex flex-wrap items-center gap-2">
          <StatusChip :tone="row.pending ? row.late ? 'bad' : 'wait' : row.outcome && row.outcome !== 'withdrawn' ? 'ok' : 'neutral'">{{ labels[row.outcome] || (row.pending ? row.late ? 'Pedido em atraso' : row.purpose === 'create' ? 'Nova emissão' : 'Revisão pedida' : 'Referência') }}</StatusChip>
          <span v-if="row.pending" class="pl-muted text-xs">Até {{ formatDate(row.due_on) }}</span>
          <span class="pl-num text-xs">{{ row.revision }}</span>
        </div>
        <Link v-if="address(row)" :href="address(row)" class="ds-link justify-self-start">{{ name(row) }}</Link>
        <strong v-else>{{ name(row) }}</strong>
        <p class="whitespace-pre-line">{{ row.reason }}</p>
        <p class="pl-muted text-xs">{{ row.by || 'Pessoa removida' }} · {{ formatDate(row.at, true) }}</p>
        <p v-if="panel.source && row.issued && row.issued.version_id !== row.version_id"><Link :href="row.issued.url" class="ds-link">Ver {{ row.issued.revision }} em vigor</Link></p>
        <p v-if="row.resolution" class="whitespace-pre-line"><strong v-if="row.response"><Link v-if="row.response_url" :href="row.response_url" class="ds-link">{{ row.response }}</Link><template v-else>{{ row.response }}</template> · </strong>{{ row.resolution }}</p>
        <p v-if="row.resolved_at" class="pl-muted text-xs">{{ row.resolved_by || 'Pessoa removida' }} · {{ formatDate(row.resolved_at, true) }}</p>
        <p v-if="row.pending && row.purpose === 'create' && !row.evidence" class="pl-muted text-xs">Conclua os pareceres e a aprovação do novo documento. A resposta fica disponível quando entrar em vigor.</p>
        <p v-else-if="row.pending && !row.evidence" class="pl-muted text-xs">Para responder, faça entrar em vigor uma nova revisão ou registe uma revisão sem alterações após este pedido.</p>
        <div v-if="row.can_respond || row.can_withdraw" class="flex flex-wrap items-center gap-x-5 gap-y-2">
          <button v-if="row.can_respond && row.evidence" type="button" class="ds-link" @click="editing = { operation: 'respond', entry: row }">Responder com {{ row.issued.revision }}</button>
          <button v-if="row.can_withdraw" type="button" class="ds-link" @click="editing = { operation: 'withdraw', entry: row }">{{ row.pending ? 'Retirar pedido' : 'Retirar ligação' }}</button>
        </div>
      </li>
    </ul>
    <DocumentDraft v-if="drafting" :origin="panel" :lab-id="panel.lab_id" @closed="drafting = false" />
    <DocumentLinkForm v-if="editing" v-bind="editing" :panel="panel" @closed="editing = null" />
  </section>
</template>
