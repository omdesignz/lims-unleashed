<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { ArrowDown, ArrowUp, Copy, Plus, Trash2 } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { toNumber } from '@/Support/calibration.mjs'
import { decisionRules, distributions, isMaterialMeasure, models as modelNotes, sources } from '@/Support/calibrationJobs.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  procedure: { type: Object, required: true },
  disciplines: { type: Object, default: () => ({}) },
  models: { type: Object, default: () => ({}) },
})

const { hasPermission } = usePermission()
const canEdit = computed(() => hasPermission('manage_calibration_resources') && props.procedure.status !== 'retired')
const statuses = { active: { label: 'Em vigor', tone: 'ok' }, draft: { label: 'Rascunho', tone: 'wait' }, retired: { label: 'Retirado', tone: 'neutral' } }

const text = value => (value === null || value === undefined ? '' : typeof value === 'number' ? String(value).replace('.', ',') : value)
function values(source) {
  const { configuration } = source
  const load = check => ({ value: text(check?.load?.value ?? 50), kind: check?.load?.kind ?? 'percent' })
  return {
    code: source.code ?? '', title: source.title ?? '', discipline: source.discipline, model: source.model, unit: source.unit ?? '', method_reference: source.method_reference ?? '', description: source.description ?? '',
    configuration: {
      points: configuration.points.map(point => ({ value: text(point.value), kind: point.kind })), repetitions: configuration.repetitions, directions: configuration.directions, conversion_factor: text(configuration.conversion_factor),
      checks: {
        repeatability: configuration.checks?.repeatability ? { readings: configuration.checks.repeatability.readings, load: load(configuration.checks.repeatability) } : null,
        eccentricity: configuration.checks?.eccentricity ? { positions: configuration.checks.eccentricity.positions, load: load(configuration.checks.eccentricity) } : null,
      },
      components: configuration.components.map(item => ({
        key: item.key, label: item.label, source: item.source, value: text(item.value), value_unit: item.value_unit ?? 'absolute', distribution: item.distribution ?? 'rectangular', sensitivity: text(item.sensitivity ?? 1), degrees_of_freedom: item.degrees_of_freedom ?? '',
      })),
      tolerance: Object.fromEntries(['absolute', 'percent_reading', 'percent_span'].map(key => [key, text(configuration.tolerance?.[key])])),
      decision_rule: configuration.decision_rule ?? 'none',
      cmc: { absolute: text(configuration.cmc?.absolute), percent_reading: text(configuration.cmc?.percent_reading) },
      environment: Object.fromEntries(['temperature_min', 'temperature_max', 'humidity_min', 'humidity_max'].map(key => [key, text(configuration.environment?.[key])])),
      accredited: Boolean(configuration.accredited),
    },
  }
}
const form = useForm(values(props.procedure))
const config = computed(() => form.configuration)
const error = path => form.errors[`configuration.${path}`]
const otherErrors = computed(() => Object.values(form.errors).length)
const saved = ref(JSON.stringify(form.data()))
const dirty = computed(() => JSON.stringify(form.data()) !== saved.value)

// --- Building blocks ------------------------------------------------------------------
const addPoint = () => config.value.points.push({ value: '', kind: config.value.points.at(-1)?.kind ?? 'percent' })
const spread = count => { form.configuration.points = Array.from({ length: count }, (_, index) => ({ value: text(Number(((100 / count) * (index + 1)).toFixed(4))), kind: 'percent' })) }
const toggleCheck = name => { config.value.checks[name] = config.value.checks[name] ? null : (name === 'repeatability' ? { readings: 5, load: { value: '50', kind: 'percent' } } : { positions: 5, load: { value: '33', kind: 'percent' } }) }
const unused = computed(() => Object.keys(sources).filter(source => ['fixed', 'resolution'].includes(source) || !config.value.components.some(item => item.source === source)))
function addComponent(source) {
  const keys = new Set(config.value.components.map(item => item.key))
  let key = source
  for (let number = 2; keys.has(key); number++) key = `${source}_${number}`
  config.value.components.push({ key, label: source === 'fixed' ? '' : sources[source].label, source, value: '', value_unit: 'absolute', distribution: 'rectangular', sensitivity: '1', degrees_of_freedom: '' })
}
function move(index, step) {
  const items = config.value.components
  items.splice(index + step, 0, items.splice(index, 1)[0])
}
const takesValue = item => ['fixed', 'resolution', 'drift'].includes(item.source)
const weakest = computed(() => config.value.repetitions < 4 && !config.value.checks.repeatability)

// --- Saving and putting in force ------------------------------------------------------
function payload(data) {
  const { configuration } = data
  return {
    ...data,
    configuration: {
      ...configuration,
      components: configuration.components.map(item => ({
        key: item.key, label: item.label, source: item.source, sensitivity: item.sensitivity,
        ...(takesValue(item) ? { value: item.value } : {}), ...(item.source === 'fixed' ? { value_unit: item.value_unit, distribution: item.distribution, degrees_of_freedom: item.degrees_of_freedom || null } : {}),
      })),
    },
  }
}
function save() {
  const options = { preserveScroll: true, onSuccess: () => { Object.assign(form, values(props.procedure)); saved.value = JSON.stringify(form.data()) } }
  form.transform(payload)
  if (props.procedure.id) form.put(route('calibration.procedures.update', props.procedure.id), options)
  else { saved.value = JSON.stringify(form.data()); form.post(route('calibration.procedures.store'), { preserveScroll: true, onError: () => { saved.value = '' } }) }
}
const action = useForm({})
const retiring = ref(false)
const approve = () => action.post(route('calibration.procedures.approve', props.procedure.id), { preserveScroll: true })
const retire = () => action.post(route('calibration.procedures.retire', props.procedure.id), { preserveScroll: true, onFinish: () => { retiring.value = false } })
const approvalProblems = computed(() => [action.errors.procedure].flat().filter(Boolean))

const leave = event => { if (dirty.value && canEdit.value) event.preventDefault() }
let stopGuard = null
onMounted(() => {
  window.addEventListener('beforeunload', leave)
  stopGuard = router.on('before', event => { if (event.detail.visit.method === 'get' && dirty.value && canEdit.value) return window.confirm('Há alterações por guardar. Sair mesmo assim?') })
})
onBeforeUnmount(() => { window.removeEventListener('beforeunload', leave); stopGuard?.() })
</script>

<template>
  <div class="pl-page space-y-6" data-template="form">
    <Head :title="procedure.id ? procedure.code : 'Novo procedimento'" />
    <PageHeader :trail="[{ title: 'Procedimentos', url: route('calibration.procedures.index') }, { title: procedure.id ? procedure.code : 'Novo' }]" :title="form.title || 'Novo procedimento'" :lede="procedure.id ? `Revisão ${procedure.revision}${procedure.approved_at ? `, aprovada por ${procedure.approved_by ?? 'sistema'} a ${formatDate(procedure.approved_at)}` : ''}` : 'Fica em rascunho até ser aprovado.'">
      <template v-if="procedure.id" #badges><StatusChip :tone="statuses[procedure.status].tone">{{ statuses[procedure.status].label }}</StatusChip></template>
      <template v-if="procedure.id && hasPermission('manage_calibration_resources')" #actions>
        <Link :href="route('calibration.procedures.create', { from: procedure.id })" class="ds-button ds-button-secondary"><Copy aria-hidden="true" /> Copiar</Link>
        <button v-if="procedure.status !== 'retired'" type="button" class="ds-button ds-button-ghost" @click="retiring = true">Retirar</button>
      </template>
    </PageHeader>

    <p v-if="procedure.status === 'active' && canEdit && dirty" role="status" class="pl-banner pl-banner-warn text-sm"><span>Ao guardar, nasce a revisão {{ procedure.revision + 1 }} em rascunho. As ordens já começadas continuam com a revisão {{ procedure.revision }}.</span></p>
    <p v-if="otherErrors" role="alert" class="ds-alert ds-alert-danger">Há {{ counted(otherErrors, 'campo') }} por rever. Nada foi guardado.</p>
    <div v-if="approvalProblems.length" role="alert" class="ds-alert ds-alert-danger"><ul class="grid gap-1"><li v-for="problem in approvalProblems" :key="problem">{{ problem }}</li></ul></div>
    <section v-if="procedure.id && procedure.status === 'draft' && procedure.missing?.length" class="pl-panel" aria-labelledby="procedure-missing">
      <div class="pl-panel-head"><h2 id="procedure-missing" class="font-semibold">Antes de aprovar</h2></div>
      <ul class="divide-y divide-[var(--pl-line)]"><li v-for="item in procedure.missing" :key="item" class="px-4 py-3 text-sm">{{ item }}</li></ul>
    </section>

    <form :aria-busy="form.processing" @submit.prevent="save">
      <fieldset :disabled="!canEdit" class="min-w-0">
        <section class="pl-form-section">
          <header><h2 class="pl-d3">Identificação</h2><p>O código e a revisão vão escritos em cada certificado.</p></header>
          <div class="pl-form-grid">
            <BaseInput v-model="form.code" label="Código" placeholder="PC-M-01" :error="form.errors.code" maxlength="40" required />
            <BaseInput v-model="form.title" label="Título" placeholder="Balanças não automáticas" :error="form.errors.title" maxlength="200" required />
            <BaseSelect v-model="form.discipline" label="Grandeza" :error="form.errors.discipline" required><option v-for="(label, key) in disciplines" :key="key" :value="key">{{ label }}</option></BaseSelect>
            <BaseInput v-model="form.unit" label="Unidade" placeholder="g, °C, bar" :error="form.errors.unit" maxlength="20" required />
            <div class="pl-span-2"><BaseInput v-model="form.method_reference" label="Norma ou guia" placeholder="EURAMET cg-18" :error="form.errors.method_reference" maxlength="255" /></div>
            <div class="pl-span-2"><BaseTextarea v-model="form.description" label="Como se faz" :rows="4" :error="form.errors.description" maxlength="8000" /></div>
          </div>
        </section>

        <section class="pl-form-section">
          <header><h2 class="pl-d3">Modelo de medição</h2><p>Diz o que se escreve na bancada e como se calcula o erro.</p></header>
          <div class="grid gap-6">
            <div class="pl-choices"><label v-for="(label, key) in models" :key="key" class="pl-choice"><RadioInput v-model="form.model" name="model" :value="key" /><span><strong>{{ modelNotes[key].label }}</strong><small>{{ modelNotes[key].note }}</small></span></label></div>
            <div v-if="form.model !== 'indication'" class="max-w-sm"><BaseInput v-model="config.conversion_factor" label="Factor de conversão" inputmode="decimal" :error="error('conversion_factor')" hint="Do padrão para a unidade do procedimento. Em pesagens de água, o factor Z. Pode mudar em cada ordem." /></div>
          </div>
        </section>

        <section class="pl-form-section">
          <header><h2 class="pl-d3">Pontos e leituras</h2><p>Em percentagem, os pontos ajustam-se à escala de cada instrumento.</p></header>
          <div class="grid gap-6">
            <div>
              <div class="flex flex-wrap items-center justify-between gap-3"><h3 class="ds-field-label">Pontos</h3><div v-if="canEdit" class="flex flex-wrap items-center gap-2 text-sm"><span class="text-[var(--pl-muted)]">Repartir a escala por</span><button v-for="count in [3, 5, 10]" :key="count" type="button" class="ds-chip" @click="spread(count)">{{ count }}</button></div></div>
              <p v-if="error('points')" class="ds-field-error" role="alert">{{ error('points') }}</p>
              <ol class="procedure-points mt-3">
                <li v-for="(point, index) in config.points" :key="index">
                  <BaseInput v-model="point.value" class="pl-num" inputmode="decimal" :aria-label="`Ponto ${index + 1}`" :aria-invalid="Boolean(error(`points.${index}.value`)) || (point.value !== '' && toNumber(point.value) === null)" />
                  <BaseSelect v-model="point.kind" :aria-label="`Unidade do ponto ${index + 1}`"><option value="percent">% da escala</option><option value="absolute">{{ form.unit || 'unidade' }}</option></BaseSelect>
                  <button type="button" class="ds-icon-button" :aria-label="`Retirar o ponto ${index + 1}`" :disabled="config.points.length === 1" @click="config.points.splice(index, 1)"><Trash2 aria-hidden="true" /></button>
                </li>
              </ol>
              <button v-if="canEdit" type="button" class="ds-button ds-button-ghost mt-3" @click="addPoint"><Plus aria-hidden="true" /> Mais um ponto</button>
            </div>
            <div class="pl-form-grid">
              <BaseInput v-model="config.repetitions" type="number" min="1" max="50" label="Leituras em cada ponto" :error="error('repetitions')" :hint="weakest ? 'Com menos de quatro leituras, o factor k cresce. Junte o ensaio de repetibilidade.' : ''" required />
              <BaseSelect v-model="config.directions" label="Sentido" :error="error('directions')"><option value="up">Só a subir</option><option value="up_down">A subir e a descer</option></BaseSelect>
            </div>
            <div class="grid gap-4">
              <h3 class="ds-field-label">Ensaios ao instrumento</h3>
              <div v-for="(check, name) in { repeatability: { title: 'Repetibilidade', note: 'A mesma carga várias vezes.', count: 'readings', label: 'Leituras' }, eccentricity: { title: 'Excentricidade', note: 'A mesma carga no centro e à volta do prato.', count: 'positions', label: 'Posições' } }" :key="name" class="border border-[var(--pl-line)] p-4">
                <label class="flex items-start gap-3 text-sm"><CheckboxInput class="mt-1" :checked="Boolean(config.checks[name])" @change="toggleCheck(name)" /><span><strong class="block font-semibold">{{ check.title }}</strong><span class="text-[var(--pl-muted)]">{{ check.note }}</span></span></label>
                <div v-if="config.checks[name]" class="mt-4 grid gap-4 sm:grid-cols-3">
                  <BaseInput v-model="config.checks[name][check.count]" type="number" min="2" max="50" :label="check.label" :error="error(`checks.${name}.${check.count}`)" />
                  <BaseInput v-model="config.checks[name].load.value" label="Carga" inputmode="decimal" :error="error(`checks.${name}.load.value`)" />
                  <BaseSelect v-model="config.checks[name].load.kind" label="Em"><option value="percent">% da escala</option><option value="absolute">{{ form.unit || 'unidade' }}</option></BaseSelect>
                </div>
              </div>
            </div>
          </div>
        </section>

        <section class="pl-form-section">
          <header><h2 class="pl-d3">Balanço de incerteza</h2><p>Cada contribuição entra como incerteza-padrão. O factor k sai dos graus de liberdade, para 95,45 %.</p></header>
          <div class="grid gap-4">
            <p v-if="error('components')" class="ds-field-error" role="alert">{{ error('components') }}</p>
            <ol class="border-t border-[var(--pl-line)]">
              <li v-for="(item, index) in config.components" :key="item.key" class="component">
                <span class="pl-num component-number">{{ index + 1 }}</span>
                <div class="component-fields">
                  <div class="component-name"><BaseInput v-model="item.label" label="Contribuição" placeholder="Nome" maxlength="160" :error="error(`components.${index}.label`)" /></div>
                  <BaseInput v-if="takesValue(item)" v-model="item.value" class="pl-num" label="Valor" inputmode="decimal" :placeholder="item.source === 'drift' || (item.source === 'resolution' && !isMaterialMeasure(form.model)) ? 'automático' : ''" :error="error(`components.${index}.value`)" />
                  <template v-if="item.source === 'fixed'">
                    <BaseSelect v-model="item.value_unit" label="Em"><option value="absolute">{{ form.unit || 'unidade' }}</option><option value="percent">% do valor</option></BaseSelect>
                    <div class="component-name"><BaseSelect v-model="item.distribution" label="Distribuição"><option v-for="(label, key) in distributions" :key="key" :value="key">{{ label }}</option></BaseSelect></div>
                    <BaseInput v-model="item.degrees_of_freedom" class="pl-num" type="number" min="1" label="Graus lib." placeholder="∞" :error="error(`components.${index}.degrees_of_freedom`)" />
                  </template>
                  <BaseInput v-model="item.sensitivity" class="pl-num" label="Sensibilidade" inputmode="decimal" :error="error(`components.${index}.sensitivity`)" />
                  <p class="component-note">{{ sources[item.source].note }}</p>
                </div>
                <div v-if="canEdit" class="flex">
                  <button type="button" class="ds-icon-button" :aria-label="`Subir ${item.label}`" :disabled="index === 0" @click="move(index, -1)"><ArrowUp aria-hidden="true" /></button>
                  <button type="button" class="ds-icon-button" :aria-label="`Descer ${item.label}`" :disabled="index === config.components.length - 1" @click="move(index, 1)"><ArrowDown aria-hidden="true" /></button>
                  <button type="button" class="ds-icon-button" :aria-label="`Retirar ${item.label}`" @click="config.components.splice(index, 1)"><Trash2 aria-hidden="true" /></button>
                </div>
              </li>
            </ol>
            <div v-if="canEdit" class="flex flex-wrap items-center gap-2"><span class="text-sm text-[var(--pl-muted)]">Juntar</span><button v-for="source in unused" :key="source" type="button" class="ds-chip" @click="addComponent(source)"><Plus class="h-3.5 w-3.5" aria-hidden="true" /> {{ sources[source].label }}</button></div>
          </div>
        </section>

        <section class="pl-form-section">
          <header><h2 class="pl-d3">Conformidade</h2><p>Usada só quando o cliente pede a declaração. A tolerância do instrumento, se existir, vale mais do que esta.</p></header>
          <div class="grid gap-6">
            <div class="pl-choices"><label v-for="(rule, key) in decisionRules" :key="key" class="pl-choice"><RadioInput v-model="config.decision_rule" name="decision" :value="key" /><span><strong>{{ rule.label }}</strong><small>{{ rule.note }}</small></span></label></div>
            <div class="grid gap-4 sm:grid-cols-3">
              <BaseInput v-model="config.tolerance.absolute" :label="`Tolerância fixa, ${form.unit || 'unidade'}`" inputmode="decimal" :error="error('tolerance.absolute')" />
              <BaseInput v-model="config.tolerance.percent_reading" label="% da leitura" inputmode="decimal" :error="error('tolerance.percent_reading')" />
              <BaseInput v-model="config.tolerance.percent_span" label="% da escala" inputmode="decimal" :error="error('tolerance.percent_span')" />
            </div>
          </div>
        </section>

        <section class="pl-form-section">
          <header><h2 class="pl-d3">Acreditação e ambiente</h2><p>Nenhum certificado declara uma incerteza menor do que a CMC.</p></header>
          <div class="grid gap-6">
            <label class="flex items-start gap-3 text-sm"><CheckboxInput v-model="config.accredited" class="mt-1" /><span><strong class="block font-semibold">Está no âmbito da acreditação</strong><span class="text-[var(--pl-muted)]">Só estes certificados mostram a referência à acreditação.</span></span></label>
            <div class="pl-form-grid">
              <BaseInput v-model="config.cmc.absolute" :label="`CMC fixa, ${form.unit || 'unidade'}`" inputmode="decimal" :error="error('cmc.absolute')" />
              <BaseInput v-model="config.cmc.percent_reading" label="CMC, % da leitura" inputmode="decimal" :error="error('cmc.percent_reading')" />
              <BaseInput v-model="config.environment.temperature_min" label="Temperatura mínima, °C" inputmode="decimal" :error="error('environment.temperature_min')" />
              <BaseInput v-model="config.environment.temperature_max" label="Temperatura máxima, °C" inputmode="decimal" :error="error('environment.temperature_max')" />
              <BaseInput v-model="config.environment.humidity_min" label="Humidade mínima, %" inputmode="decimal" :error="error('environment.humidity_min')" />
              <BaseInput v-model="config.environment.humidity_max" label="Humidade máxima, %" inputmode="decimal" :error="error('environment.humidity_max')" />
            </div>
          </div>
        </section>
      </fieldset>

      <NextStepBar v-if="canEdit || (procedure.status === 'draft' && hasPermission('approve_calibrations'))" :label="dirty || !procedure.id ? 'Por guardar' : statuses[procedure.status].label">
        <template v-if="dirty || !procedure.id">{{ procedure.status === 'active' ? 'Guardar cria uma nova revisão.' : 'Guarde antes de aprovar.' }}</template>
        <template v-else-if="procedure.status === 'draft'">{{ procedure.missing?.length ? `${procedure.missing.length === 1 ? 'Falta um dado' : `Faltam ${procedure.missing.length} dados`} para poder aprovar.` : 'Está completo. Aprove para usar nas próximas ordens.' }}</template>
        <template v-else>Pode ser escolhido na recepção.</template>
        <template #actions>
          <button v-if="canEdit" type="submit" class="ds-button" :class="dirty || !procedure.id ? 'ds-button-primary' : 'ds-button-secondary'" :disabled="form.processing || (Boolean(procedure.id) && !dirty)">{{ form.processing ? 'A guardar…' : 'Guardar' }}</button>
          <button v-if="procedure.id && procedure.status === 'draft' && !dirty && hasPermission('approve_calibrations')" type="button" class="ds-button ds-button-primary" :disabled="action.processing || Boolean(procedure.missing?.length)" @click="approve">Aprovar</button>
        </template>
      </NextStepBar>
    </form>

    <ConfirmDialog v-if="retiring" title="Retirar este procedimento?" description="Deixa de aparecer na recepção. As calibrações já feitas mantêm-no." variant="danger" confirm="Retirar" cancel="Voltar" @canceled="retiring = false" @confirmed="retire" />
  </div>
</template>

<style scoped>
.procedure-points { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 280px), 1fr)); gap: 12px 24px; }
.procedure-points li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr) 40px; gap: 8px; align-items: center; }
.component { display: grid; grid-template-columns: 20px minmax(0, 1fr) auto; gap: 12px; align-items: start; border-bottom: 1px solid var(--pl-line); padding: 16px 0; }
.component-number { padding-top: 34px; color: var(--pl-muted); font-size: var(--type-body); }
.component > .flex { padding-top: 26px; }
.component-fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 12px; align-items: start; }
.component-name { grid-column: span 2; }
.component-note { grid-column: 1 / -1; color: var(--pl-muted); font-size: var(--type-caption); }
@media (max-width: 767px) { .component { grid-template-columns: minmax(0, 1fr); } .component-number { display: none; } .component > .flex { padding-top: 0; } }
</style>
