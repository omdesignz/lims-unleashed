<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { shortName } from '@/Support/responsibilities.mjs'
import { trainingGap } from '@/Support/competence.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineEmits(['start'])

/** Who may do what. A competence that rests on one person, or on nobody, comes first. */
const props = defineProps({ people: { type: Array, required: true }, capabilities: { type: Array, required: true }, canEdit: Boolean })
const states = {
  active: { label: 'Autorizado', mark: '●', tone: 'ok' },
  expiring_soon: { label: 'A caducar', mark: '◐', tone: 'wait' },
  expiring_critical: { label: 'A caducar', mark: '◐', tone: 'wait' },
  scheduled: { label: 'Começa depois', mark: '○', tone: 'neutral' },
  expired: { label: 'Caducada', mark: '×', tone: 'bad' },
  suspended: { label: 'Suspensa', mark: 'Ⅱ', tone: 'bad' },
  training: { label: 'Em formação', mark: '◇', tone: 'neutral' },
}
const filter = ref(null)
const person = ref(null)
const search = ref('')
const holders = capability => Object.values(capability.holders)
const tests = { none: item => item.able === 0, single: item => item.able === 1, expiring: item => holders(item).some(row => row.monitoring_status.startsWith('expiring')), expired: item => holders(item).some(row => row.monitoring_status === 'expired') }
const cells = computed(() => [['none', 'Sem cobertura', 'bad'], ['single', 'Só uma pessoa', 'wait'], ['expiring', 'A caducar', 'wait'], ['expired', 'Validade ultrapassada', 'bad']].map(([key, label, tone]) => ({ key, label, tone, value: props.capabilities.filter(tests[key]).length })))
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const shown = computed(() => props.capabilities.filter(item => (!filter.value || tests[filter.value](item)) && (!person.value || item.holders[person.value]) && fold(`${item.name} ${item.departments.join(' ')}`).includes(fold(search.value.trim()))))
const columns = computed(() => props.people.filter(item => props.capabilities.some(row => row.holders[item.id])))
const compact = computed(() => columns.value.length > 4)
const target = row => row.plan_id ? route('competence-plans.show', row.plan_id) : props.canEdit ? route('users.edit', row.user_id) : undefined
const without = computed(() => props.people.filter(item => !columns.value.includes(item)))
const names = computed(() => Object.fromEntries(props.people.map(item => [item.id, item.name])))
/** What the authorisation is worth today, with the date that matters for it. */
const standing = (row) => {
  if (row.monitoring_status === 'training') return 'Em formação · Até ' + formatDate(row.due_on)
  if (row.monitoring_status === 'suspended') return 'Autorização suspensa'
  if (row.monitoring_status === 'scheduled' && row.authorized_from) return `Começa a ${formatDate(row.authorized_from)}`
  if (row.monitoring_status === 'expired' && row.authorized_until) return `Caducou a ${formatDate(row.authorized_until)}`
  return `${states[row.monitoring_status]?.label ?? 'Por confirmar'}${row.authorized_until ? ` até ${formatDate(row.authorized_until)}` : ''}`
}
</script>

<template>
  <div class="min-w-0 space-y-5">
    <div v-if="!capabilities.length" class="ds-empty-state grid justify-items-start gap-2 p-6">
      <p class="font-semibold">Ainda sem actividades registadas.</p>
      <p class="max-w-xl text-sm pl-muted">Acompanhe aqui a cobertura de cada actividade e departamento.</p>
      <button v-if="canEdit" type="button" class="ds-link" @click="$emit('start', {})">Registar necessidade</button>
      <Link v-else :href="route('users.index')" class="ds-link">Abrir pessoas</Link>
    </div>
    <template v-else>
      <StateCells :items="cells" :model-value="filter" label="Atenção" @update:model-value="filter = filter === $event ? null : $event" />
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="w-full sm:w-80"><BaseInput v-model="search" type="search" label="Procurar" placeholder="Competência ou área" /></div>
        <p class="pl-muted flex flex-wrap gap-x-5 gap-y-1 text-sm">
          <span v-if="person">Só {{ names[person] }} <button type="button" class="ds-link" @click="person = null">Ver todos</button></span>
          <span role="status">{{ counted(shown.length, 'competência', 'competências') }}</span>
        </p>
      </div>
      <div v-if="shown.length" class="cm-wide" tabindex="0" role="region" aria-label="Competências e pessoas">
        <DataTable :stack="false" class="cm" :class="{ 'cm-compact': compact }">
          <thead>
            <tr>
              <th scope="col">Competência</th>
              <th scope="col" class="text-right">Autorizados</th>
              <th v-for="item in columns" :key="item.id" scope="col">
                <button type="button" :aria-pressed="person === item.id" :title="'Ver só ' + item.name" @click="person = person === item.id ? null : item.id">
                  <span>{{ shortName(item.name) }}</span>
                </button>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in shown" :key="item.key">
              <th scope="row">
                {{ item.name }}
                <small>{{ item.departments.join(', ') || 'Todo o laboratório' }}</small>
                <small v-if="item.training">{{ counted(item.training, 'plano em curso', 'planos em curso') }}</small>
                <button v-if="canEdit && item.capability !== '*'" type="button" class="ds-table-action mt-1" :aria-label="'Planear formação para ' + item.name" @click="$emit('start', trainingGap(item))">
                  <Plus aria-hidden="true" /> Planear
                </button>
              </th>
              <td class="text-right"><b class="pl-num cm-able" :data-thin="item.able < 2 || undefined">{{ item.able }}</b></td>
              <td v-for="own in columns" :key="own.id">
                <component :is="target(item.holders[own.id]) ? Link : 'span'" v-if="item.holders[own.id]" :href="target(item.holders[own.id])"
                  :class="compact ? 'cm-mark' : 'cm-label'" :data-tone="states[item.holders[own.id].monitoring_status]?.tone"
                  :title="own.name + ' · ' + standing(item.holders[own.id])">
                  <template v-if="compact">
                    <span aria-hidden="true">{{ states[item.holders[own.id].monitoring_status]?.mark }}</span>
                    <span class="sr-only">{{ standing(item.holders[own.id]) }}</span>
                  </template>
                  <StatusChip v-else :tone="states[item.holders[own.id].monitoring_status]?.tone">{{ standing(item.holders[own.id]) }}</StatusChip>
                </component>
                <button v-else-if="canEdit && item.capability !== '*'" type="button" class="cm-mark cm-gap" :aria-label="'Planear ' + item.name + ' para ' + own.name" @click="$emit('start', trainingGap(item, own.id))"><Plus class="size-4" aria-hidden="true" /></button>
                <span v-else>—</span>
              </td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <div v-else class="grid justify-items-start gap-2 text-sm">
        <p class="pl-muted">Nenhuma competência com estes filtros.</p>
        <button type="button" class="ds-link" @click="person = null; filter = null; search = ''">Limpar filtros</button>
      </div>
      <ul v-if="shown.length" class="cm-list">
        <li v-for="item in shown" :key="item.key">
          <p class="flex justify-between gap-4">
            <strong class="wrap-anywhere">{{ item.name }}
              <span class="block text-xs pl-muted">{{ item.departments.join(', ') || 'Todo o laboratório' }}</span>
              <span v-if="item.training" class="block text-xs pl-muted">{{ counted(item.training, 'plano em curso', 'planos em curso') }}</span>
            </strong>
            <span class="cm-able pl-num" :data-thin="item.able < 2 || undefined">{{ item.able }}</span>
          </p>
          <button v-if="canEdit && item.capability !== '*'" type="button" class="ds-table-action justify-self-start" @click="$emit('start', trainingGap(item))"><Plus aria-hidden="true" /> Planear formação</button>
          <ul>
            <li v-for="row in holders(item)" :key="row.id">
              <component :is="target(row) ? Link : 'span'" :href="target(row)" :class="{ 'ds-link': target(row) }">{{ names[row.user_id] }}</component>
              <StatusChip :tone="states[row.monitoring_status]?.tone">{{ standing(row) }}</StatusChip>
            </li>
          </ul>
        </li>
      </ul>
      <p v-if="shown.length && compact" class="cm-legend">
        <span v-for="key in ['active', 'expiring_soon', 'scheduled', 'expired', 'suspended', 'training']" :key="key">
          <i class="cm-mark" :data-tone="states[key].tone" aria-hidden="true">{{ states[key].mark }}</i> {{ states[key].label }}
        </span>
      </p>
      <p v-if="without.length" class="pl-muted text-sm">Sem autorização ou plano ·
        <template v-for="(item, index) in without" :key="item.id">{{ index ? ', ' : '' }}<button v-if="canEdit" type="button" class="ds-link" :aria-label="'Planear formação para ' + item.name" @click="$emit('start', { user_ids: [item.id] })">{{ item.name }}</button><template v-else>{{ item.name }}</template></template>.
      </p>
    </template>
  </div>
</template>

<style scoped>
.cm-wide { overflow-x: auto; }
.cm :deep(thead th) { vertical-align: bottom; }
.cm :deep(thead th:nth-child(n + 3)) { width: 52px; padding-inline: 2px; text-align: center; }
.cm thead button { display: inline-flex; min-width: 40px; justify-content: center; padding: 6px 0; }
.cm-compact thead button > span { writing-mode: vertical-rl; rotate: 180deg; font-weight: 500; white-space: nowrap; }
.cm:not(.cm-compact) :deep(thead th:nth-child(n + 3)) { width: 18%; min-width: 144px; padding-inline: 8px; }
.cm:not(.cm-compact) thead button { padding: 2px 6px; white-space: normal; }
.cm .cm-label { display: inline-flex; align-items: center; justify-content: center; max-width: 180px; min-height: 36px; padding: 4px; font-size: var(--type-caption); white-space: normal; }
.cm a.cm-label:hover { text-decoration: underline; }
.cm .cm-gap { border: 1px dashed var(--pl-line); color: var(--pl-muted); }
.cm .cm-gap:is(:hover, :focus-visible) { color: var(--pl-accent-text); border-color: currentColor; }
.cm thead button:is(:hover, [aria-pressed='true']) { color: var(--pl-accent-text); }
.cm tbody th { min-width: 240px; padding: 6px 12px; text-align: left; font-weight: 600; }
.cm tbody th small { display: block; color: var(--pl-muted); font-size: var(--type-caption); font-weight: 400; }
.cm tbody td:nth-child(n + 3) { padding: 4px 2px; text-align: center; }
.cm-able { font-size: var(--type-lead); font-weight: 500; }
.cm-able[data-thin] { color: var(--pl-bad); }
.cm-mark { display: inline-grid; width: 36px; height: 32px; place-items: center; font-style: normal; font-size: var(--type-lead); line-height: 1; }
a.cm-mark:hover { background: var(--pl-layer); }
.cm-mark[data-tone='ok'] { color: var(--pl-accent-text); }
.cm-mark:is([data-tone='wait'], [data-tone='bad']) { color: var(--pl-bad); }
.cm-mark[data-tone='neutral'] { color: var(--pl-muted); }
.cm-legend { display: flex; flex-wrap: wrap; gap: 4px 20px; color: var(--pl-muted); font-size: var(--type-caption); }
.cm-legend > span { display: inline-flex; align-items: center; }
.cm-list { display: none; }
@media (max-width: 767px) {
  .cm-wide, .cm-legend { display: none; }
  .cm-list { display: grid; }
  .cm-list > li { display: grid; gap: 8px; border-top: 1px solid var(--pl-line); padding: 14px 0; font-size: var(--type-body); }
  .cm-list > li > ul > li { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 12px; padding: 5px 0; }
}
</style>
