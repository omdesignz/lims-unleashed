<script setup>
import MethodStudyLinks from '@/Components/MethodStudyLinks.vue'
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, FileCheck2, FileDown, Plus } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import MaterialCertificateDetails from './MaterialCertificateDetails.vue'
import MaterialCertificateForm from './MaterialCertificateForm.vue'
import MaterialCertificateReview from './MaterialCertificateReview.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  focus: Number,
  record: { type: Object, required: true }, lot: { type: Object, required: true },
  revision: { type: String, required: true }, today: { type: String, required: true },
})
const mode = ref('')
const current = computed(() => props.record.versions[0])
const tone = version => ({ approved: 'ok', pending: 'wait', withdrawn: 'bad', returned: 'wait' })[version.decision]
</script>

<template>
  <section class="pl-panel min-w-0" aria-label="Certificação do material">
    <div class="pl-panel-head flex-wrap gap-3">
      <h2 class="pl-k">Material de referência</h2>
      <div class="inline-flex flex-wrap items-center gap-3">
        <StatusChip v-if="current" :tone="tone(current)">{{ current.label }}</StatusChip>
        <StatusChip v-else tone="wait">Sem documento</StatusChip>
        <a :href="route('vap-inventory.reference-materials.record', lot.id)" class="ds-link inline-flex items-center gap-1 text-sm">
          <FileDown class="size-4" aria-hidden="true" /> Ficha PDF
        </a>
      </div>
    </div>
    <MethodStudyLinks :methods="record.methods" class="m-4" />
    <div :id="current ? 'material-v' + current.version : undefined" class="grid min-w-0 scroll-mt-24 gap-4 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div v-if="current" class="min-w-0 wrap-anywhere">
          <h3 class="pl-d3">{{ current.number }}</h3>
          <p class="mt-1 text-xs pl-muted">Versão {{ current.version }} · {{ current.reference }}</p>
        </div>
        <p v-else class="min-w-0 flex-1 text-sm pl-muted">Registe o documento do produtor, os valores atribuídos e a rastreabilidade declarada.</p>
        <button v-if="record.submit" type="button" class="ds-button ds-button-primary" @click="mode = 'submit'">
          <Plus aria-hidden="true" /> {{ current?.decision === 'returned' ? 'Corrigir e reenviar' : current ? 'Nova versão' : 'Registar certificado' }}
        </button>
        <button v-if="record.review" type="button" class="ds-button ds-button-primary" @click="mode = 'review'">
          <FileCheck2 aria-hidden="true" /> Verificar documento
        </button>
      </div>
      <p v-if="record.independent" class="pl-banner pl-banner-warn text-sm">Outro responsável autorizado deve verificar este documento.</p>
      <p v-if="lot.material_released_on && lot.release_state === 'released'" class="text-sm pl-muted">Lote libertado em {{ formatDate(lot.material_released_on) }}.</p>
      <MaterialCertificateDetails v-if="current" :version="current" :unit="lot.item.unit" />
      <Link v-for="issue in record.incidents" :key="issue.id" :href="issue.url" class="flex flex-wrap items-center gap-2 border-t border-[var(--pl-line)] pt-3 text-sm">
        <span class="ds-link min-w-0 wrap-anywhere">{{ issue.reference }} · {{ issue.number }}</span>
        <span class="ml-auto text-xs">{{ issue.status }}</span><ArrowUpRight aria-hidden="true" class="size-4" />
      </Link>
      <button v-if="record.withdraw" type="button" class="ds-link justify-self-start text-sm text-[var(--pl-bad)]" @click="mode = 'withdraw'">
        Retirar certificado<span v-if="current.version > 1"> · v{{ current.version }}</span>
      </button>
    </div>
    <details v-for="version in record.versions.slice(1)" :key="version.id" :id="'material-v' + version.version" :open="focus === version.version"
      class="scroll-mt-24 border-t border-[var(--pl-line)] p-5 text-sm wrap-anywhere">
      <summary class="cursor-pointer font-medium">Versão {{ version.version }} · {{ version.number }} · {{ version.label }}</summary>
      <p class="pl-banner pl-banner-warn mt-3">Versão anterior. A decisão actual do lote consta da versão {{ current.version }}.</p>
      <MaterialCertificateDetails class="mt-4" :version="version" :unit="lot.item.unit" />
    </details>
    <MaterialCertificateForm v-if="mode === 'submit'" :lot="lot" :record="record" :revision="revision" :today="today" @close="mode = ''" />
    <MaterialCertificateReview v-if="mode === 'review' || mode === 'withdraw'" :lot="lot" :record="record" :revision="revision"
      :today="today" :withdraw="mode === 'withdraw'" @close="mode = ''" />
  </section>
</template>
