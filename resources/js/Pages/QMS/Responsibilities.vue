<script setup>
import { computed, ref } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import { Archive, FileDown, Plus, Search } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import ResponsibilityGrid from './partials/ResponsibilityGrid.vue'
import ResponsibilityForm from './partials/ResponsibilityForm.vue'
import ClauseStrip from './partials/ClauseStrip.vue'
import { issueLabels, payload, rolesOf, serious, stateLabels, toggleRole, workload } from '@/Support/responsibilities.mjs'
import { counted } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  entries: { type: Array, required: true },
  people: { type: Array, default: () => [] },
  missing: { type: Array, default: () => [] },
  catalogueSize: { type: Number, default: 0 },
  users: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  canManage: Boolean,
})
const lab = computed(() => usePage().props.laboratory.active_lab)

const view = ref('matrix')
const search = ref('')
const area = ref('')
const only = ref('')
const clause = ref(null)
const person = ref(null)
const everyone = ref(false)

const fold = text => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const nameOf = computed(() => Object.fromEntries([...props.people, ...props.users].map(item => [item.id, item.name])))
const areas = computed(() => [...new Set(props.entries.map(entry => entry.process_area))].sort((a, b) => a.localeCompare(b, 'pt')))
const failing = computed(() => props.entries.filter(entry => entry.issues.some(issue => serious.includes(issue))))
const alone = computed(() => props.entries.filter(entry => entry.issues.includes('no_deputy')))
const matches = computed(() => {
  const query = fold(search.value.trim())
  return props.entries.filter(entry => (!area.value || entry.process_area === area.value)
    && (!clause.value || entry.clause === clause.value)
    && (!person.value || rolesOf(entry, person.value).length > 0)
    && (only.value === 'failing' ? failing.value.includes(entry) : only.value === 'alone' ? alone.value.includes(entry) : only.value === '' ? entry.state !== 'inactive' : entry.state === only.value)
    && (!query || fold([entry.activity, entry.process_area, entry.clause, entry.department?.name, entry.consulted_roles, entry.informed_roles, entry.evidence_requirement, ...[entry.responsible_user_id, entry.accountable_user_id, entry.deputy_user_id, ...(entry.consulted_user_ids ?? []), ...(entry.informed_user_ids ?? [])].map(id => nameOf.value[id])].join(' ')).includes(query)))
})
const states = computed(() => ['live', 'scheduled', 'expired', 'inactive'].filter(state => props.entries.some(entry => entry.state === state)))
const filtered = computed(() => Boolean(search.value || area.value || only.value || clause.value || person.value))
function reset() {
  search.value = area.value = only.value = ''
  clause.value = person.value = null
}

// Everyone named in the matrix has a column; a manager can open the rest of the laboratory.
const columns = computed(() => {
  const named = [...props.people]
  const rest = props.users.filter(user => !named.some(item => item.id === user.id)).map(user => ({ ...user, member: true }))
  return (everyone.value || (named.length < 8 && rest.length <= 12) ? [...named, ...rest] : named).sort((a, b) => a.name.localeCompare(b.name, 'pt'))
})
const hidden = computed(() => props.users.length + props.people.filter(item => !item.member).length - columns.value.length)
const loads = computed(() => workload(props.entries, props.people))
const heaviest = computed(() => Math.max(1, ...loads.value.map(row => row.load)))

const saving = ref(null)
const refused = ref('')
function assign(entry, id, role) {
  if (saving.value) return
  saving.value = entry.id
  refused.value = ''
  router.put(route('responsibility-matrix.update', entry.id), { ...payload(entry), ...toggleRole(entry, id, role), context_lab_id: lab.value.id, revision: entry.revision }, {
    preserveScroll: true, preserveState: true,
    onError: errors => { refused.value = Object.values(errors)[0] },
    onFinish: () => { saving.value = null },
  })
}

const editing = ref(null)
const open = entry => { editing.value = entry }
const openMissing = item => open({ clause: item.clause, process_area: item.process_area, activity: item.activity, evidence_requirement: item.evidence })
const starter = useForm({})
const addMissing = () => starter.transform(() => ({ context_lab_id: lab.value.id, clauses: props.missing.map(item => item.clause) })).post(route('responsibility-matrix.starter'), { preserveScroll: true })
function pickClause(key) {
  const gap = props.missing.find(item => item.clause === key)
  if (gap && props.canManage) return openMissing(gap)
  view.value = 'matrix'
  clause.value = clause.value === key ? null : key
}
function showPerson(id, onlyAlone = false) {
  reset()
  person.value = id
  if (onlyAlone) only.value = 'alone'
  view.value = 'matrix'
}

const archiving = ref(null)
const archive = useForm({})
function confirmArchive() {
  if (archive.processing) return
  const record = archiving.value
  archive.transform(() => ({ context_lab_id: record.lab_id, revision: record.revision })).delete(route('responsibility-matrix.destroy', record.id), {
    preserveScroll: true,
    onSuccess: () => { archiving.value = null; editing.value = null },
  })
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Matriz de responsabilidades" :trail="[{ title: 'Matriz de responsabilidades' }]" lede="Quem faz, quem aprova e quem assume em cada actividade do laboratório.">
      <template #badges><StatusChip v-if="!canManage" tone="neutral">Só de leitura</StatusChip></template>
      <template #actions>
        <a v-if="entries.length" :href="route('responsibility-matrix.pdf')" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> PDF</a>
        <button v-if="canManage" type="button" class="ds-button ds-button-primary" @click="open({})"><Plus aria-hidden="true" class="size-4" /> Nova actividade</button>
      </template>
    </PageHeader>

    <ClauseStrip :entries="entries" :missing="missing" :size="catalogueSize" :selected="clause" :can-manage="canManage" @pick="pickClause">
      <button v-if="canManage && missing.length" type="button" class="ds-button ds-button-secondary" :disabled="starter.processing" @click="addMissing">
        <Plus aria-hidden="true" class="size-4" /> {{ starter.processing ? 'A acrescentar…' : missing.length === 1 ? 'Acrescentar a que falta' : `Acrescentar as ${missing.length} em falta` }}
      </button>
    </ClauseStrip>

    <template v-if="entries.length">
      <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3 border-b border-[var(--pl-line)]">
        <nav class="pl-tabs !border-b-0" aria-label="Ver a matriz">
          <button type="button" class="pl-tab" :aria-pressed="view === 'matrix'" @click="view = 'matrix'">Actividades <span class="pl-num">{{ entries.length }}</span></button>
          <button type="button" class="pl-tab" :aria-pressed="view === 'people'" @click="view = 'people'">Pessoas <span class="pl-num">{{ people.length }}</span></button>
        </nav>
        <div v-if="view === 'matrix'" class="flex flex-wrap gap-2 pb-2">
          <button type="button" class="rm-count" :aria-pressed="only === 'failing'" @click="only = only === 'failing' ? '' : 'failing'"><b class="pl-num" :class="{ 'text-[var(--pl-bad)]': failing.length }">{{ failing.length }}</b> por resolver</button>
          <button type="button" class="rm-count" :aria-pressed="only === 'alone'" @click="only = only === 'alone' ? '' : 'alone'"><b class="pl-num">{{ alone.length }}</b> sem substituto</button>
        </div>
      </div>

      <template v-if="view === 'matrix'">
        <div class="flex flex-wrap items-center gap-3">
          <label class="pl-filter min-w-[240px] flex-1 border-b border-[var(--pl-line)]"><Search aria-hidden="true" class="size-4" /><span class="sr-only">Procurar na matriz</span><BaseInput v-model="search" data-bare type="search" class="pl-filter-input" placeholder="Actividade, pessoa, cláusula ou evidência" /></label>
          <BaseSelect v-model="area" aria-label="Área" class="w-52"><option value="">Todas as áreas</option><option v-for="name in areas" :key="name" :value="name">{{ name }}</option></BaseSelect>
          <BaseSelect v-if="states.length > 1 || only" v-model="only" aria-label="Estado" class="w-44">
            <option value="">Todos os estados</option><option value="failing">Por resolver</option><option value="alone">Sem substituto</option><option v-for="state in states" :key="state" :value="state">{{ stateLabels[state] }}</option>
          </BaseSelect>
          <button v-if="person" type="button" class="ds-chip" @click="person = null">{{ nameOf[person] }} ×</button>
          <button v-if="filtered" type="button" class="ds-link" @click="reset">Limpar</button>
        </div>
        <p v-if="refused" role="alert" class="pl-banner pl-banner-bad text-sm">{{ refused }}</p>
        <ResponsibilityGrid v-if="matches.length" :entries="matches" :columns="columns" :names="nameOf" :can-manage="canManage" :saving="saving" @assign="assign" @open="open" @person="showPerson" />
        <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6"><p>Nenhuma actividade corresponde ao filtro.</p><button type="button" class="ds-button ds-button-secondary mt-2" @click="reset">Limpar o filtro</button></div>
        <button v-if="canManage && (hidden > 0 || everyone)" type="button" class="ds-link" @click="everyone = !everyone">{{ everyone ? 'Mostrar só quem tem actividades' : `Mostrar mais ${counted(hidden, 'pessoa', 'pessoas')} do laboratório` }}</button>
      </template>

      <section v-else aria-label="Carga por pessoa" class="rm-people">
        <article v-for="row in loads" :key="row.id">
          <div class="min-w-0">
            <button type="button" class="text-left font-semibold wrap-anywhere hover:underline" @click="showPerson(row.id)">{{ row.name }}</button>
            <StatusChip v-if="!row.member" tone="bad" class="ml-2">Já não está no laboratório</StatusChip>
          </div>
          <div class="rm-load" role="img" :aria-label="`${row.counts.R} como responsável, ${row.counts.A} como aprovador`">
            <i :style="{ width: `${(row.counts.R / heaviest) * 100}%` }" /><i :style="{ width: `${(row.counts.A / heaviest) * 100}%` }" />
          </div>
          <dl><div v-for="(count, role) in row.counts" :key="role"><dt>{{ role }}</dt><dd class="pl-num" :class="{ 'text-[var(--pl-faint)]': !count }">{{ count }}</dd></div></dl>
          <button v-if="row.alone.length" type="button" class="ds-link text-left" @click="showPerson(row.id, true)">{{ counted(row.alone.length, 'actividade sem substituto', 'actividades sem substituto') }}</button>
          <span v-else class="text-sm text-[var(--pl-muted)]">{{ row.counts.R ? 'Tudo com substituto' : '' }}</span>
        </article>
        <p v-if="!loads.length" class="p-6 text-sm text-[var(--pl-muted)]">Ninguém foi ainda associado a uma actividade.</p>
      </section>
    </template>

    <section v-else class="ds-empty-state grid justify-items-start gap-2 p-6">
      <h2 class="pl-d3">Ainda não há responsabilidades definidas.</h2>
      <p class="max-w-xl text-sm text-[var(--pl-muted)]">{{ canManage ? 'Comece pelas actividades que a ISO/IEC 17025 espera de um laboratório e diga quem responde por cada uma.' : 'Quando alguém as registar, aparecem aqui.' }}</p>
      <button v-if="canManage" type="button" class="ds-button ds-button-primary mt-2" :disabled="starter.processing" @click="addMissing">{{ starter.processing ? 'A acrescentar…' : `Começar com ${missing.length} actividades` }}</button>
    </section>

    <ResponsibilityForm v-if="editing" :key="editing.id ?? 'new'" :entry="editing" :lab-id="lab.id" :users="users" :departments="departments" :areas="areas" :names="nameOf" :can-manage="canManage" @closed="editing = null">
      <template #archive><button v-if="editing.id" type="button" class="ds-button ds-button-ghost" @click="archive.clearErrors(); archiving = editing"><Archive aria-hidden="true" class="size-4" /> Arquivar</button></template>
    </ResponsibilityForm>
    <ConfirmDialog v-if="archiving" title="Arquivar actividade?" :description="`«${archiving.activity}» sai da matriz. O histórico é conservado.`" :confirm="archive.processing ? 'A arquivar…' : 'Arquivar'" :disabled="archive.processing" keep-open-on-confirm @confirmed="confirmArchive" @canceled="archiving = null">
      <p v-if="archive.hasErrors" class="ds-field-error" role="alert">{{ Object.values(archive.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.rm-count { display: inline-flex; min-height: 32px; align-items: center; gap: 6px; border: 1px solid transparent; padding: 0 10px; color: var(--pl-muted); font-size: var(--type-caption); }
.rm-count:hover { color: var(--pl-fg); background: var(--pl-layer); }
.rm-count[aria-pressed="true"] { border-color: var(--pl-fg); color: var(--pl-fg); }
.rm-count b { font-size: var(--type-body); font-weight: 600; }
.rm-people { border-top: 1px solid var(--pl-line); }
.rm-people > article { display: grid; grid-template-columns: minmax(180px, 1.2fr) minmax(140px, 1fr) auto minmax(180px, 0.9fr); align-items: center; gap: 12px 28px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; }
.rm-people dl { display: flex; gap: 4px; }
.rm-people dl > div { display: grid; min-width: 34px; justify-items: center; gap: 2px; }
.rm-people dt { color: var(--pl-muted); font-size: var(--type-caption); }
.rm-load { display: flex; height: 8px; gap: 2px; background: var(--pl-layer); }
.rm-load > i:first-child { background: var(--pl-accent); }
.rm-load > i:last-child { background: color-mix(in srgb, var(--pl-accent) 40%, var(--pl-layer)); }
@media (max-width: 900px) { .rm-people > article { grid-template-columns: minmax(0, 1fr) auto; } .rm-load { order: 3; grid-column: 1 / -1; } }
</style>
