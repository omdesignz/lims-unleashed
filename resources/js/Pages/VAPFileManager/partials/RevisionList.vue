<script setup>
import { computed, nextTick, ref } from 'vue'
import { diffLines } from 'diff'
import { X } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatSize, standing } from '@/Support/documents.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

/** Every revision kept, newest first: what changed, who approved it, and how two of them differ. */
const props = defineProps({
  fileId: { type: String, required: true },
  versions: { type: Array, required: true },
  shown: { type: String, default: null },
  state: { type: String, required: true },
  canRestore: Boolean,
})
const emit = defineEmits(['show', 'restore'])

const comparisonVersions = ref({})
const diffResult = ref([])
const oldContent = ref('')
const newContent = ref('')
const comparisonError = ref('')
const isComparing = ref(false)
const showComparison = ref(false)
const panel = ref(null)

const sortedVersions = computed(() => {
  return [...props.versions].sort((a, b) => {
    const revisionOrder = (b.revision_code || '').localeCompare(a.revision_code || '', undefined, { numeric: true })

    return revisionOrder || new Date(b.created_at) - new Date(a.created_at)
  })
})
const previousVersion = version => sortedVersions.value[sortedVersions.value.indexOf(version) + 1] ?? null
const canCompareVersions = (newer, older) => newer.preview === 'text' && older?.preview === 'text'

async function compareVersions(newer, older) {
  if (isComparing.value) return

  comparisonError.value = ''
  isComparing.value = true

  try {
    const response = await fetch(route('files.versions.compare', { file: props.fileId, older: older.id, newer: newer.id }), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })

    if (!response.ok) {
      comparisonError.value = response.status === 413
        ? 'Estas revisões são demasiado grandes para comparar aqui.'
        : 'Não foi possível comparar estas revisões. Tente novamente.'
      return
    }

    const comparison = await response.json()
    comparisonVersions.value = { newer, older }
    oldContent.value = comparison.older.text
    newContent.value = comparison.newer.text
    diffResult.value = diffLines(oldContent.value, newContent.value)
    showComparison.value = true
  } catch {
    comparisonError.value = 'Não foi possível comparar estas revisões. Tente novamente.'
  } finally {
    isComparing.value = false
  }
}

function closeComparison() {
  showComparison.value = false
  comparisonVersions.value = {}
  diffResult.value = []
  oldContent.value = ''
  newContent.value = ''
}
async function compare(version) {
  await compareVersions(version, previousVersion(version))
  if (showComparison.value) nextTick(() => panel.value?.focus())
}
// Long stretches that did not change are folded; three lines of context stay on each side.
const changes = computed(() => diffResult.value.flatMap((change, index, all) => {
  const lines = change.value.replace(/\n$/, '').split('\n')
  if (change.added || change.removed || lines.length <= 8) return [{ ...change, lines }]
  const before = index === 0 ? [] : lines.slice(0, 3)
  const after = index === all.length - 1 ? [] : lines.slice(-3)
  return [{ lines: before }, { hidden: lines.length - before.length - after.length }, { lines: after }].filter(part => part.hidden || part.lines?.length)
}))
</script>

<template>
  <section class="pl-panel" aria-labelledby="revisions-title">
    <header class="pl-panel-head"><h2 id="revisions-title" class="pl-k">Revisões</h2></header>
    <p v-if="comparisonError" role="alert" class="pl-banner pl-banner-bad m-4 text-sm">{{ comparisonError }}</p>
    <ol class="rv">
      <li v-for="version in sortedVersions" :key="version.id" :data-shown="version.id === shown || undefined">
        <div class="rv-code"><b class="pl-num">{{ version.revision_code }}</b><StatusChip v-if="standing(version, state).label" :tone="standing(version, state).tone">{{ standing(version, state).label }}</StatusChip></div>
        <div class="min-w-0">
          <p class="wrap-anywhere">{{ version.change_reason || 'Sem motivo registado' }}</p>
          <p v-if="version.approval_reason" class="wrap-anywhere"><strong>Decisão</strong> · {{ version.approval_reason }}</p>
          <p class="rv-meta">{{ version.creator || 'Pessoa removida' }}, {{ formatDate(version.created_at) }}<template v-if="version.approved_at"> · Aprovada por {{ version.approver || 'pessoa removida' }} a {{ formatDate(version.approved_at) }}</template> · {{ formatSize(version.size) }}</p>
        </div>
        <div class="rv-actions">
          <button v-if="version.id !== shown" type="button" class="ds-link" @click="emit('show', version.id)">Ver</button>
          <button v-if="canCompareVersions(version, previousVersion(version))" type="button" class="ds-link" :disabled="isComparing" @click="compare(version)">{{ isComparing ? 'A comparar…' : `Comparar com ${previousVersion(version).revision_code}` }}</button>
          <button v-if="canRestore && !version.working" type="button" class="ds-link" @click="emit('restore', version)">Repor</button>
        </div>
      </li>
    </ol>
    <div v-if="showComparison" ref="panel" tabindex="-1" class="rv-diff" role="region" aria-label="Comparação de revisões">
      <header><strong>De {{ comparisonVersions.older?.revision_code }} para {{ comparisonVersions.newer?.revision_code }}</strong><button type="button" class="ds-icon-button" aria-label="Fechar comparação" @click="closeComparison"><X aria-hidden="true" class="size-4" /></button></header>
      <p v-if="!diffResult.some(change => change.added || change.removed)" class="p-4 text-sm">O texto é igual.</p>
      <pre v-else><template v-for="(change, index) in changes" :key="index"><span v-if="change.hidden" class="rv-hidden">{{ counted(change.hidden, 'linha igual', 'linhas iguais') }}</span><template v-else><span v-for="(line, at) in change.lines" :key="at" :data-kind="change.added ? 'added' : change.removed ? 'removed' : undefined"><i>{{ change.added ? '+' : change.removed ? '−' : ' ' }}</i>{{ line || ' ' }}</span></template></template></pre>
    </div>
  </section>
</template>

<style scoped>
.rv > li { display: grid; grid-template-columns: 150px minmax(0, 1fr) auto; align-items: start; gap: 6px 20px; padding: 14px 20px; font-size: var(--type-body); }
.rv > li + li { border-top: 1px solid var(--pl-line); }
.rv > li[data-shown] { box-shadow: inset 3px 0 var(--pl-accent); }
.rv-code { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; }
.rv-code b { font-weight: 600; }
.rv-meta { margin-top: 2px; color: var(--pl-muted); font-size: var(--type-caption); }
.rv-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 4px 14px; }
.rv-diff { border-top: 1px solid var(--pl-line-strong); outline: none; }
.rv-diff > header { display: flex; align-items: center; justify-content: space-between; padding: 8px 12px 8px 20px; font-size: var(--type-body); }
.rv-diff > pre { max-height: 60vh; overflow: auto; border-top: 1px solid var(--pl-line); font: var(--type-caption)/1.6 var(--pl-mono); }
.rv-diff span { display: block; min-width: 100%; width: max-content; padding: 0 20px 0 8px; white-space: pre; }
.rv-diff i { display: inline-block; width: 20px; color: var(--pl-muted); font-style: normal; }
.rv-diff [data-kind='added'] { background: color-mix(in srgb, var(--pl-ok) 12%, transparent); }
.rv-diff [data-kind='removed'] { background: color-mix(in srgb, var(--pl-bad) 10%, transparent); }
.rv-hidden { padding-left: 28px !important; background: var(--pl-layer); color: var(--pl-muted); }
@media (max-width: 767px) { .rv > li { grid-template-columns: minmax(0, 1fr); } .rv-actions { justify-content: flex-start; } }
</style>
