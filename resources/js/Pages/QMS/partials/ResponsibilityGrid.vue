<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { Pencil } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { byArea, holds, issueLabels, roles, rolesOf, serious, shortName, stateLabels } from '@/Support/responsibilities.mjs'

/**
 * Activities against people. A manager gives or takes a role on the crossing itself; on a
 * phone the same entries read as a list, because a grid of names does not fit one.
 */
const props = defineProps({
  entries: { type: Array, required: true },
  columns: { type: Array, required: true },
  names: { type: Object, required: true },
  canManage: Boolean,
  saving: { type: Number, default: null },
})
const emit = defineEmits(['assign', 'open', 'person'])

const areas = computed(() => byArea(props.entries))
const picked = ref(null)
const menu = ref(null)
const grid = ref(null)
let origin = null
let opened = null
const entry = computed(() => props.entries.find(item => item.id === picked.value?.entry))

function pick(event, row, person) {
  if (picked.value?.entry === row.id && picked.value.person === person.id) return close()
  origin = event.currentTarget
  const box = origin.getBoundingClientRect()
  const width = 264
  const height = 268
  picked.value = {
    entry: row.id, person: person.id, name: person.name,
    left: Math.min(Math.max(12, box.left + box.width / 2 - width / 2), window.innerWidth - width - 12),
    top: box.bottom + height > window.innerHeight ? Math.max(12, box.top - height) : box.bottom + 4,
  }
  opened = { top: box.top, left: box.left }
  nextTick(() => menu.value?.querySelector('button')?.focus({ preventScroll: true }))
}
function close(refocus = true) {
  picked.value = null
  if (refocus && origin?.isConnected) origin.focus()
}
function away(event) {
  if (picked.value && !menu.value?.contains(event.target) && !origin?.contains(event.target)) close(false)
}
// The menu stays with the crossing it belongs to: once that moves away, it closes.
function moved() {
  if (!picked.value || !origin) return
  const box = origin.getBoundingClientRect()
  if (Math.abs(box.top - opened.top) > 24 || Math.abs(box.left - opened.left) > 24) close(false)
}
onMounted(() => {
  document.addEventListener('pointerdown', away)
  window.addEventListener('scroll', moved, true)
  window.addEventListener('resize', moved)
})
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', away)
  window.removeEventListener('scroll', moved, true)
  window.removeEventListener('resize', moved)
})
const holders = row => [['R', row.responsible_user_id], ['A', row.accountable_user_id], ['S', row.deputy_user_id]].filter(([, id]) => id)
const others = row => [['Consulta', row.consulted_roles], ['Informa', row.informed_roles]].filter(([, text]) => text)
</script>

<template>
  <div class="rg">
    <p class="rg-legend"><span v-for="(role, key) in roles" :key="key"><b :data-role="key">{{ key }}</b> {{ role.label }}</span></p>

    <div ref="grid" class="rg-scroll" tabindex="0" role="region" aria-label="Matriz de actividades e pessoas">
      <DataTable :stack="false" class="rg-table">
        <thead>
          <tr>
            <th scope="col">Actividade</th>
            <th v-for="person in columns" :key="person.id" scope="col" :data-gone="person.member === false || undefined"><button type="button" :title="person.member === false ? `${person.name} já não está no laboratório` : `Ver só ${person.name}`" @click="emit('person', person.id)"><span>{{ shortName(person.name) }}</span></button></th>
            <th scope="col">Situação</th>
          </tr>
        </thead>
        <tbody v-for="group in areas" :key="group.area">
          <tr class="rg-area"><th scope="rowgroup" :colspan="columns.length + 2">{{ group.area }}</th></tr>
          <tr v-for="row in group.rows" :key="row.id" :data-dim="row.state !== 'live' || undefined" :aria-busy="saving === row.id || undefined">
            <th scope="row">
              <button type="button" class="rg-name" @click="emit('open', row)">{{ row.activity }}<Pencil v-if="canManage" aria-hidden="true" class="size-3.5" /></button>
              <small><span v-if="row.clause" class="pl-num">{{ row.clause }}</span><span v-for="[label, text] in others(row)" :key="label">{{ label }}: {{ text }}</span></small>
            </th>
            <td v-for="person in columns" :key="person.id">
              <button v-if="canManage && (person.member !== false || rolesOf(row, person.id).length)" type="button" :disabled="saving !== null" :aria-label="`${row.activity}, ${person.name}: ${rolesOf(row, person.id).map(role => roles[role].label).join(', ') || 'sem papel'}`" :aria-expanded="picked?.entry === row.id && picked.person === person.id" aria-haspopup="true" @click="pick($event, row, person)">
                <b v-for="role in rolesOf(row, person.id)" :key="role" :data-role="role">{{ role }}</b><i v-if="!rolesOf(row, person.id).length" aria-hidden="true">+</i>
              </button>
              <span v-else><b v-for="role in rolesOf(row, person.id)" :key="role" :data-role="role" :title="roles[role].label">{{ role }}</b></span>
            </td>
            <td class="rg-state">
              <StatusChip v-if="row.state !== 'live'" :tone="row.state === 'expired' ? 'bad' : 'neutral'">{{ stateLabels[row.state] }}</StatusChip>
              <template v-else><span v-for="issue in row.issues" :key="issue" :data-serious="serious.includes(issue) || undefined">{{ issueLabels[issue] }}</span></template>
            </td>
          </tr>
        </tbody>
      </DataTable>
    </div>

    <div class="rg-list">
      <section v-for="group in areas" :key="group.area">
        <h3 class="pl-k">{{ group.area }}</h3>
        <button v-for="row in group.rows" :key="row.id" type="button" @click="emit('open', row)">
          <strong>{{ row.activity }}</strong>
          <span v-for="[role, id] in holders(row)" :key="role"><b :data-role="role">{{ role }}</b> {{ names[id] }}</span>
          <StatusChip v-if="row.state !== 'live'" :tone="row.state === 'expired' ? 'bad' : 'neutral'">{{ stateLabels[row.state] }}</StatusChip>
          <small v-for="issue in row.state === 'live' ? row.issues : []" :key="issue" :data-serious="serious.includes(issue) || undefined">{{ issueLabels[issue] }}</small>
        </button>
      </section>
    </div>

    <div v-if="picked && entry" ref="menu" class="rg-menu" role="group" :aria-label="`Papel de ${picked.name}`" :style="{ left: `${picked.left}px`, top: `${picked.top}px` }" @keydown.esc.stop="close()">
      <p><strong>{{ picked.name }}</strong><span>{{ entry.activity }}</span></p>
      <button v-for="(role, key) in roles" :key="key" type="button" :aria-pressed="holds(entry, picked.person, key)" :disabled="saving !== null" @click="emit('assign', entry, picked.person, key)"><b :data-role="key">{{ key }}</b><span>{{ role.label }}<small>{{ role.note }}</small></span></button>
    </div>
  </div>
</template>

<style scoped>
.rg-legend { display: flex; flex-wrap: wrap; gap: 8px 18px; margin-bottom: 12px; color: var(--pl-muted); font-size: var(--type-caption); }
b[data-role] { display: inline-grid; width: 24px; height: 24px; place-items: center; border: 1px solid var(--pl-line-strong); color: var(--pl-fg); font: 600 var(--type-caption)/1 var(--pl-mono); }
b[data-role="R"] { border-color: var(--pl-accent); background: var(--pl-accent); color: var(--pl-accent-ink); }
b[data-role="A"] { border: 2px solid var(--pl-accent); color: var(--pl-accent-text); }
b[data-role="S"] { border-style: dashed; border-color: var(--pl-accent); color: var(--pl-accent-text); }
b[data-role="C"], b[data-role="I"] { border-color: transparent; color: var(--pl-muted); }
.rg-scroll { overflow-x: auto; border-top: 1px solid var(--pl-line); }
.rg-table { width: max-content; min-width: 100%; border-collapse: separate; border-spacing: 0; font-size: var(--type-body); }
th, td { border-bottom: 1px solid var(--pl-line); text-align: left; vertical-align: middle; }
thead th { height: 150px !important; padding: 10px 0 !important; vertical-align: bottom !important; background: var(--pl-bg); }
thead th:first-child { padding-right: 16px !important; }
thead th:not(:first-child, :last-child) { width: 44px; min-width: 44px; text-align: center; }
thead th:last-child { padding-left: 16px !important; }
thead button { display: inline-flex; max-height: 130px; align-items: flex-start; }
thead button span { overflow: hidden; max-height: 130px; writing-mode: vertical-rl; transform: rotate(180deg); white-space: nowrap; text-overflow: ellipsis; font-weight: 500; text-transform: none; letter-spacing: 0; }
thead button:hover span { color: var(--pl-accent-text); }
thead th[data-gone] span { color: var(--pl-bad); text-decoration: line-through; }
.rg-scroll th:first-child { position: sticky; left: 0; z-index: 1; width: 320px; min-width: 240px; max-width: 360px; background: var(--pl-bg); }
.rg-area th { position: static !important; max-width: none !important; padding: 22px 0 8px; color: var(--pl-muted); font: 500 var(--type-caption)/1 var(--pl-mono); letter-spacing: 0.06em; }
tbody th[scope="row"] { padding: 9px 16px 9px 0; font-weight: 400; }
.rg-name { display: inline-flex; align-items: baseline; gap: 8px; text-align: left; font-weight: 500; overflow-wrap: anywhere; }
.rg-name svg { flex: none; opacity: 0; }
.rg-name:hover { color: var(--pl-accent-text); }
.rg-name:is(:hover, :focus-visible) svg { opacity: 1; }
th small { display: flex; flex-wrap: wrap; gap: 2px 10px; margin-top: 2px; color: var(--pl-muted); font-size: var(--type-caption); }
tbody td:not(.rg-state) { width: 44px; min-width: 44px; border-left: 1px solid var(--pl-line); padding: 0; text-align: center; }
td > button, td > span { display: inline-flex; min-width: 43px; min-height: 44px; align-items: center; justify-content: center; gap: 2px; padding: 0 3px; }
td > button i { color: var(--pl-faint); font-style: normal; opacity: 0; }
td > button:is(:hover, :focus-visible) { background: var(--pl-layer); }
td > button:is(:hover, :focus-visible) i { opacity: 1; }
td > button[aria-expanded="true"] { outline: 2px solid var(--pl-fg); outline-offset: -2px; }
tr[data-dim] > * { opacity: 0.55; }
tr[aria-busy] { opacity: 0.5; }
.rg-state { min-width: 150px; border-left: 1px solid var(--pl-line); padding: 6px 0 6px 16px; }
.rg-state > span:not([class]) { display: block; min-height: 0; color: var(--pl-muted); font-size: var(--type-caption); }
[data-serious] { color: var(--pl-bad) !important; font-weight: 600; }
.rg-list { display: none; }
.rg-menu { position: fixed; z-index: 40; width: 264px; border: 1px solid var(--pl-line-strong); background: var(--pl-bg); }
.rg-menu > p { display: grid; gap: 2px; border-bottom: 1px solid var(--pl-line); padding: 10px 12px; font-size: var(--type-caption); }
.rg-menu > p span { color: var(--pl-muted); }
.rg-menu > button { display: flex; width: 100%; align-items: center; gap: 12px; padding: 5px 12px; text-align: left; font-size: var(--type-body); }
.rg-menu > button:is(:hover, :focus-visible) { background: var(--pl-layer); }
.rg-menu > button[aria-pressed="true"] { box-shadow: inset 3px 0 var(--pl-accent); font-weight: 600; }
.rg-menu small { display: block; color: var(--pl-muted); font-size: var(--type-caption); font-weight: 400; }
@media (max-width: 767px) {
  .rg-scroll { display: none; }
  .rg-list { display: grid; gap: 24px; }
  .rg-list h3 { padding-bottom: 8px; border-bottom: 1px solid var(--pl-line); }
  .rg-list button { display: grid; width: 100%; justify-items: start; gap: 6px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; text-align: left; font-size: var(--type-body); }
  .rg-list button > span { display: inline-flex; align-items: center; gap: 8px; }
  .rg-list small { color: var(--pl-muted); font-size: var(--type-caption); }
}
</style>
