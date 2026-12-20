<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowDown, ArrowUp, FileDown, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import RiskForm from './partials/RiskForm.vue'
import RiskMap from './partials/RiskMap.vue'
import { issueText, levelFor, placeOf } from '@/Support/risks.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  risks: { type: Array, required: true },
  areas: { type: Object, required: true },
  kinds: { type: Object, required: true },
  treatments: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  draft: { type: Object, default: null },
  labId: { type: Number, required: true },
  canManage: Boolean,
})
const creating = ref(props.draft)
const view = ref('risk')
const aim = ref(false)
const cell = ref(null)
const area = ref(null)
const views = computed(() => [['risk', 'Riscos', props.risks.filter(item => item.kind === 'risk' && item.status === 'open')], ['opportunity', 'Oportunidades', props.risks.filter(item => item.kind === 'opportunity' && item.status === 'open')], ['closed', 'Encerrados', props.risks.filter(item => item.status === 'closed')]])
const shown = computed(() => views.value.find(([key]) => key === view.value)[2])
const listed = computed(() => shown.value.filter(item => (!cell.value || placeOf(item, aim.value).join('-') === cell.value) && (!area.value || item.area === area.value)))
const byArea = computed(() => Object.entries(props.areas).map(([key, label]) => ({ key, label, items: shown.value.filter(item => item.area === key) })).filter(item => item.items.length)
  .sort((a, b) => Math.max(...b.items.map(item => item.score)) - Math.max(...a.items.map(item => item.score))))
const attention = computed(() => shown.value.filter(item => item.issues.length).length)
function show(key) { view.value = key; cell.value = null; area.value = null }
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Riscos e oportunidades" :trail="[{ title: 'Riscos e oportunidades' }]" lede="O que pode correr mal ou melhor, o que se faz por isso e quando se volta a olhar.">
      <template #actions><a v-if="risks.some(item => item.status === 'open')" :href="route('risks.pdf')" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> PDF</a><button v-if="canManage" type="button" class="ds-button ds-button-primary" @click="creating = { kind: view === 'opportunity' ? 'opportunity' : 'risk' }"><Plus aria-hidden="true" class="size-4" /> Novo registo</button></template>
    </PageHeader>

    <div v-if="!risks.length" class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Ainda sem riscos nem oportunidades.</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">Comece pelos que podem afectar a validade dos resultados e a imparcialidade.</p><button v-if="canManage" type="button" class="ds-button ds-button-primary mt-2" @click="creating = {}">Novo registo</button></div>
    <template v-else>
      <div class="pl-tabs" role="group" aria-label="Mostrar"><button v-for="[key, label, items] in views" :key="key" type="button" class="pl-tab" :aria-pressed="view === key" @click="show(key)">{{ label }} <span class="pl-num">{{ items.length }}</span></button></div>
      <div class="rk">
        <section class="rk-map" aria-label="Mapa">
          <header v-if="view !== 'closed'" class="flex flex-wrap items-center justify-between gap-3"><div class="pl-segmented" role="group" aria-label="Avaliação mostrada"><button type="button" :aria-pressed="!aim" @click="aim = false; cell = null">Agora</button><button type="button" :aria-pressed="aim" @click="aim = true; cell = null">Pretendido</button></div></header>
          <RiskMap v-model="cell" :records="shown" :aim="aim" />
          <ul class="rk-areas" aria-label="Por área"><li v-for="item in byArea" :key="item.key"><button type="button" :aria-pressed="area === item.key" @click="area = area === item.key ? null : item.key"><span>{{ item.label }}</span><span class="pl-num">{{ item.items.length }}</span></button></li></ul>
        </section>
        <section aria-labelledby="list-title" class="min-w-0">
          <header class="rk-head"><h2 id="list-title" class="text-sm"><strong>{{ counted(listed.length, 'registo', 'registos') }}</strong>{{ attention && !cell && !area ? `, ${attention} a precisar de atenção` : '' }}</h2><button v-if="cell || area" type="button" class="ds-link text-sm" @click="cell = null; area = null">Mostrar todos</button></header>
          <ul v-if="listed.length" class="rk-list">
            <li v-for="item in listed" :key="item.id">
              <span class="rk-score" :data-kind="item.kind" :data-level="item.level"><strong class="pl-num">{{ item.score }}</strong><small v-if="item.before !== null && item.before !== item.score"><ArrowDown v-if="item.score < item.before" aria-hidden="true" class="size-3" /><ArrowUp v-else aria-hidden="true" class="size-3" /><span class="sr-only">era</span> {{ item.before }}</small></span>
              <div class="min-w-0"><Link :href="route('risks.show', item.id)" class="rk-title">{{ item.title }}</Link><small>{{ [item.reference, areas[item.area], item.owner].filter(Boolean).join(' · ') }}</small>
                <p v-if="item.issues.length" class="rk-issue">{{ item.issues.map(issue => issueText[issue](item)).join('. ') }}</p></div>
              <div class="rk-side"><StatusChip :tone="levelFor(item).tone">{{ levelFor(item).label }}</StatusChip><small v-if="item.plan_done_at">Tratado a {{ formatDate(item.plan_done_at) }}</small><small v-else-if="item.due_at">Tratar até {{ formatDate(item.due_at) }}</small><small v-else-if="item.next_review_at">Avaliar a {{ formatDate(item.next_review_at) }}</small></div>
            </li>
          </ul>
          <p v-else class="py-6 text-sm text-[var(--pl-muted)]">{{ shown.length ? 'Nenhum registo com este filtro.' : 'Nada aqui.' }}</p>
        </section>
      </div>
    </template>
    <RiskForm v-if="creating" :risk="creating" :lab-id="labId" :areas="areas" :kinds="kinds" :treatments="treatments" :people="people" @closed="creating = null" />
  </div>
</template>

<style scoped>
.rk { display: grid; grid-template-columns: minmax(340px, 5fr) minmax(0, 7fr); align-items: start; gap: 40px; }
.rk-map { display: grid; gap: 20px; }
.rk-areas { display: grid; grid-template-columns: 1fr 1fr; column-gap: 24px; }
.rk-areas button { display: flex; width: 100%; min-height: 36px; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 1px solid var(--pl-line); font-size: var(--type-body); text-align: left; }
.rk-areas button:hover { color: var(--pl-accent-text); }
.rk-areas button[aria-pressed='true'] { border-color: var(--pl-accent); color: var(--pl-accent-text); font-weight: 600; }
.rk-head { display: flex; min-height: 36px; align-items: center; justify-content: space-between; gap: 16px; border-bottom: 1px solid var(--pl-line-strong); }
.rk-list > li { display: grid; grid-template-columns: 56px minmax(0, 1fr) auto; align-items: center; gap: 16px; border-bottom: 1px solid var(--pl-line); padding: 14px 0; font-size: var(--type-body); }
.rk-list small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.rk-title { font-weight: 600; overflow-wrap: anywhere; }
.rk-title:hover { color: var(--pl-accent-text); }
.rk-issue { margin-top: 2px; color: var(--pl-bad); font-size: var(--type-caption); }
.rk-score { display: grid; justify-items: center; gap: 3px; border-left: 3px solid var(--pl-faint); padding-left: 8px; }
.rk-score > strong { font-size: var(--type-section); line-height: 1; }
.rk-score > small { display: inline-flex; align-items: center; gap: 2px; font-family: var(--pl-mono); }
.rk-score[data-level='medium'], .rk-score[data-kind='opportunity'] { border-color: var(--pl-accent); }
.rk-score[data-kind='risk']:is([data-level='high'], [data-level='critical']) { border-color: var(--pl-bad); }
.rk-side { display: grid; justify-items: end; gap: 4px; text-align: right; }
@media (max-width: 1099px) { .rk { grid-template-columns: minmax(0, 1fr); gap: 28px; } }
@media (max-width: 767px) { .rk-list > li { grid-template-columns: 48px minmax(0, 1fr); } .rk-side { grid-column: 2; grid-auto-flow: column; align-items: center; justify-content: start; gap: 12px; } .rk-areas { grid-template-columns: minmax(0, 1fr); } .rk-areas button { min-height: 44px; } }
</style>
