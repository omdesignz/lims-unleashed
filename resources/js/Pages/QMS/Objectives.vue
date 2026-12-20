<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import ObjectiveForm from './partials/ObjectiveForm.vue'
import PeriodStrip from './partials/PeriodStrip.vue'
import { aim, amount, frequencies, periodName, standing, standingLabel } from '@/Support/objectives.mjs'
import { counted } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({ objectives: { type: Array, required: true }, indicators: { type: Array, required: true }, people: { type: Array, default: () => [] }, labId: { type: Number, required: true }, today: { type: String, required: true }, canManage: Boolean })
const creating = ref(null)
const order = ['missed', 'empty', 'met', 'closed']
const rows = computed(() => props.objectives.map(item => ({ ...item, state: standing(item, item.track) })).sort((a, b) => order.indexOf(a.state.key) - order.indexOf(b.state.key)))
const active = computed(() => rows.value.filter(item => item.status === 'active'))
const closed = computed(() => rows.value.filter(item => item.status === 'closed'))
const measured = computed(() => active.value.filter(item => ['met', 'missed'].includes(item.state.key)))
const met = computed(() => measured.value.filter(item => item.state.key === 'met').length)
const missing = computed(() => active.value.reduce((sum, item) => sum + item.state.missing, 0))
const unused = computed(() => props.indicators.filter(item => !active.value.some(row => row.source === item.key)))
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Objectivos da qualidade" :trail="[{ title: 'Objectivos da qualidade' }]" lede="O que o laboratório se propôs e o que os números dizem, período a período.">
      <template v-if="canManage" #actions><button type="button" class="ds-button ds-button-primary" @click="creating = {}"><Plus aria-hidden="true" class="size-4" /> Novo objectivo</button></template>
    </PageHeader>
    <div v-if="!objectives.length" class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Ainda sem objectivos.</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">Alguns medem-se sozinhos com os registos do laboratório; os outros registam-se à mão.</p><button v-if="canManage" type="button" class="ds-button ds-button-primary mt-2" @click="creating = {}">Novo objectivo</button></div>
    <template v-else>
      <p v-if="active.length" class="ob-sum"><strong v-if="measured.length"><span class="pl-num">{{ met }}</span> de <span class="pl-num">{{ measured.length }}</span> {{ measured.length === 1 ? 'objectivo cumprido' : 'objectivos cumpridos' }} no último período</strong><strong v-else>Ainda sem períodos concluídos</strong><span v-if="missing">{{ counted(missing, 'período por registar', 'períodos por registar') }}</span></p>
      <ul v-if="active.length" class="ob">
        <li v-for="item in active" :key="item.id">
          <div class="min-w-0"><Link :href="route('quality-objectives.show', item.id)" class="ob-title">{{ item.title }}</Link><small>{{ [frequencies[item.frequency].label, item.source === 'manual' ? 'registo à mão' : 'medido pelos registos', item.owner].filter(Boolean).join(' · ') }}</small></div>
          <div class="ob-now"><strong class="pl-num">{{ amount(item.state.last?.value, item.unit) }}</strong><small>{{ item.state.last ? `${periodName(item.state.last.start, item.frequency)}${item.state.last.closed ? '' : ', a decorrer'}` : aim(item) }}</small></div>
          <div class="ob-trend"><Sparkline v-if="item.track.filter(period => period.value !== null).length > 1" :values="item.track.map(period => period.value)" :min="item.direction === 'at_least' ? item.target : null" :max="item.direction === 'at_most' ? item.target : null" :label="`${item.title}: ${item.track.length} períodos`" /><PeriodStrip :track="item.track" :objective="item" /></div>
          <div class="ob-state"><StatusChip :tone="item.state.tone">{{ standingLabel(item, item.state) }}</StatusChip><small>{{ item.state.missing ? counted(item.state.missing, 'período por registar', 'períodos por registar') : aim(item) }}</small></div>
        </li>
      </ul>
      <section v-if="canManage && unused.length" aria-labelledby="ready-title"><h2 id="ready-title" class="mb-2 text-sm font-semibold">O laboratório já tem dados para medir</h2><ul class="ob-ready"><li v-for="item in unused" :key="item.key"><button type="button" @click="creating = { source: item.key, title: item.label, unit: item.unit, direction: item.direction }"><Plus aria-hidden="true" class="size-4" /><span><strong>{{ item.label }}</strong><small>{{ item.detail }}</small></span></button></li></ul></section>
      <section v-if="closed.length" aria-labelledby="closed-title"><h2 id="closed-title" class="mb-2 text-sm font-semibold">Encerrados</h2><ul class="ob-closed"><li v-for="item in closed" :key="item.id"><Link :href="route('quality-objectives.show', item.id)" class="ds-link">{{ item.title }}</Link><span class="text-[var(--pl-muted)]">{{ aim(item) }}</span><PeriodStrip :track="item.track" :objective="item" /></li></ul></section>
    </template>
    <ObjectiveForm v-if="creating" :objective="creating" :lab-id="labId" :indicators="indicators" :people="people" @closed="creating = null" />
  </div>
</template>

<style scoped>
.ob-sum { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 24px; border-bottom: 1px solid var(--pl-line-strong); padding-bottom: 10px; }
.ob-sum > strong { font-size: var(--type-lead); }
.ob-sum > span { color: var(--pl-bad); font-size: var(--type-body); }
.ob > li { display: grid; grid-template-columns: minmax(0, 1.5fr) 150px minmax(180px, 1fr) 190px; align-items: center; gap: 24px; border-bottom: 1px solid var(--pl-line); padding: 18px 0; font-size: var(--type-body); }
.ob small, .ob-ready small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.ob-title { font-size: var(--type-lead); font-weight: 600; overflow-wrap: anywhere; }
.ob-title:hover { color: var(--pl-accent-text); }
.ob-now > strong { font-size: var(--type-section); font-weight: 500; line-height: 1.2; white-space: nowrap; }
.ob-trend { display: grid; gap: 8px; }
.ob-state { display: grid; justify-items: end; gap: 4px; text-align: right; }
.ob-ready { display: flex; flex-wrap: wrap; gap: 1px; border: 1px solid var(--pl-line); background: var(--pl-line); }
.ob-ready > li { flex: 1 1 280px; }
.ob-ready button { display: flex; width: 100%; height: 100%; gap: 12px; background: var(--pl-bg); padding: 14px 16px; font-size: var(--type-body); text-align: left; }
.ob-ready button:hover { background: var(--pl-layer); }
.ob-ready svg { flex: none; margin-top: 2px; color: var(--pl-accent-text); }
.ob-closed > li { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 24px; border-bottom: 1px solid var(--pl-line); padding: 12px 0; font-size: var(--type-body); }
.ob-closed > li > :last-child { margin-left: auto; }
@media (max-width: 1099px) { .ob > li { grid-template-columns: minmax(0, 1fr) auto; gap: 12px 20px; } .ob-trend { grid-row: 2; } .ob-now { grid-row: 2; grid-column: 2; text-align: right; } .ob-state { grid-row: 1; grid-column: 2; } }
@media (max-width: 767px) { .ob > li { grid-template-columns: minmax(0, 1fr); } .ob > li > * { grid-column: 1; grid-row: auto; justify-items: start; text-align: left; } .ob > li > .ob-trend { justify-items: stretch; } }
</style>
