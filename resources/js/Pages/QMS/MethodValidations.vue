<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import ValidationForm from './partials/ValidationForm.vue'
import { exact } from '@/Support/methodValidation.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({ validations: { type: Array, required: true }, characteristics: { type: Object, required: true }, kinds: { type: Object, required: true }, people: { type: Array, default: () => [] }, parameters: { type: Array, default: () => [] }, labId: { type: Number, required: true }, canManage: Boolean })
const creating = ref(false)
const search = ref('')
const state = ref(null)
const fails = item => item.progress.some(study => study.meets === false)
const tests = { study: item => item.status === 'draft' && !fails(item), failed: item => item.status === 'draft' && fails(item), approved: item => item.status === 'approved' && !item.review_late, review: item => item.status === 'approved' && item.review_late }
const cells = computed(() => [['study', 'Em estudo', 'run'], ['failed', 'Não cumprem', 'bad'], ['review', 'Por rever', 'wait'], ['approved', 'Aprovados', 'ok']].map(([key, label, tone]) => ({ key, label, tone, value: props.validations.filter(tests[key]).length })))
const fold = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const shown = computed(() => props.validations.filter(item => (!state.value || tests[state.value](item)) && fold([item.title, item.method, item.matrix, item.parameter?.name, item.parameter?.code, item.reference].filter(Boolean).join(' ')).includes(fold(search.value.trim())))
  .sort((a, b) => (a.status === 'approved' && !a.review_late) - (b.status === 'approved' && !b.review_late)))
const range = item => (item.range_min === null && item.range_max === null ? '' : `${item.range_min === null ? 'até ' : `${exact(item.range_min)} a `}${item.range_max === null ? '…' : exact(item.range_max)}${item.unit ? ` ${item.unit}` : ''}`)
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Validação de métodos" :trail="[{ title: 'Validação de métodos' }]" lede="A prova de que cada método serve para o uso que se lhe dá, com as leituras e as contas.">
      <template v-if="canManage" #actions><button type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" class="size-4" /> Novo estudo</button></template>
    </PageHeader>
    <div v-if="!validations.length" class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Ainda sem estudos.</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">Uma verificação confirma um método normalizado; uma validação prova um método do laboratório.</p><button v-if="canManage" type="button" class="ds-button ds-button-primary mt-2" @click="creating = true">Novo estudo</button></div>
    <template v-else>
      <StateCells :items="cells" :model-value="state" label="Estado dos estudos" @update:model-value="state = state === $event ? null : $event" />
      <div class="flex flex-wrap items-end justify-between gap-4"><BaseInput v-model="search" type="search" label="Procurar" placeholder="Método, parâmetro ou matriz" class="w-full sm:w-80" /><p class="text-sm text-[var(--pl-muted)]" role="status">{{ counted(shown.length, 'estudo', 'estudos') }}</p></div>
      <ul v-if="shown.length" class="mv">
        <li v-for="item in shown" :key="item.id">
          <div class="min-w-0"><Link :href="route('method-validations.show', item.id)" class="mv-title">{{ item.title }}</Link><small>{{ [item.reference, kinds[item.kind], item.method, item.matrix, range(item)].filter(Boolean).join(' · ') }}</small></div>
          <ul v-if="item.progress.length" class="mv-studies" aria-label="Características"><li v-for="study in item.progress" :key="study.id" :data-meets="study.meets === null ? 'open' : study.meets ? 'yes' : 'no'">{{ study.name }}<span class="sr-only">: {{ study.meets === null ? 'por concluir' : study.meets ? 'cumpre' : 'não cumpre' }}</span></li></ul>
          <span v-else class="text-sm text-[var(--pl-muted)]">Sem características</span>
          <div class="mv-state"><StatusChip v-if="item.status === 'approved'" :tone="item.review_late ? 'wait' : 'ok'">{{ item.review_late ? 'Por rever' : 'Aprovado' }}</StatusChip><StatusChip v-else :tone="fails(item) ? 'bad' : 'run'">{{ fails(item) ? 'Não cumpre' : 'Em estudo' }}</StatusChip><small>{{ item.review_due_at ? `Rever até ${formatDate(item.review_due_at)}` : item.responsible || '' }}</small></div>
        </li>
      </ul>
      <p v-else class="text-sm text-[var(--pl-muted)]">Nenhum estudo com este filtro.</p>
    </template>
    <ValidationForm v-if="creating" :lab-id="labId" :kinds="kinds" :people="people" :parameters="parameters" @closed="creating = false" />
  </div>
</template>

<style scoped>
.mv { border-top: 1px solid var(--pl-line-strong); }
.mv > li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 160px; align-items: center; gap: 28px; border-bottom: 1px solid var(--pl-line); padding: 16px 0; font-size: var(--type-body); }
.mv small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.mv-title { font-weight: 600; overflow-wrap: anywhere; }
.mv-title:hover { color: var(--pl-accent-text); }
.mv-studies { display: flex; flex-wrap: wrap; gap: 4px; }
.mv-studies > li { border: 1px solid var(--pl-line-strong); border-left-width: 3px; padding: 3px 8px; font-size: var(--type-caption); }
.mv-studies > [data-meets='yes'] { border-left-color: var(--pl-ok); }
.mv-studies > [data-meets='no'] { border-color: var(--pl-bad); color: var(--pl-bad); }
.mv-studies > [data-meets='open'] { border-style: dashed; color: var(--pl-muted); }
.mv-state { display: grid; justify-items: end; gap: 4px; text-align: right; }
@media (max-width: 1023px) { .mv > li { grid-template-columns: minmax(0, 1fr) auto; gap: 12px 20px; } .mv > li > :nth-child(2) { grid-column: 1 / -1; grid-row: 2; } }
</style>
