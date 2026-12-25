import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')
const setting = read('resources/js/Components/LaboratoryApprovalChain.vue')
const labPage = read('resources/js/Pages/VAPLabs/Show.vue')
const queues = read('resources/js/Pages/Analysis/Index.vue')
const workflow = read('resources/js/Pages/Analysis/ResultsWorkflow.vue')
const review = read('resources/js/Components/results/ResultReviewSurface.vue')
const css = read('resources/css/app.css')
const routes = read('routes/web.php')
const lifecycle = read('resources/js/Pages/VAPNonConformities/NonConformityLifecycle.vue')
const nonConformityPage = read('resources/js/Pages/VAPNonConformities/Show.vue')
const needPage = read('resources/js/Pages/VAPInventory/Needs/Show.vue')
const needsList = read('resources/js/Pages/VAPInventory/Needs/Index.vue')

test('the screens that show the approval flows compile', () => {
  for (const path of [
    'resources/js/Components/LaboratoryApprovalChain.vue',
    'resources/js/Pages/VAPLabs/Show.vue',
    'resources/js/Pages/Analysis/Index.vue',
    'resources/js/Pages/Analysis/ResultsWorkflow.vue',
    'resources/js/Components/results/ResultReviewSurface.vue',
    'resources/js/Pages/VAPNonConformities/NonConformityLifecycle.vue',
    'resources/js/Pages/VAPNonConformities/Show.vue',
    'resources/js/Pages/VAPInventory/Needs/Show.vue',
    'resources/js/Pages/VAPInventory/Needs/Index.vue',
  ]) {
    const { descriptor, errors } = parse(read(path), { filename: path })
    assert.deepEqual(errors, [], path)
    const script = compileScript(descriptor, { id: path })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: path, id: path, compilerOptions: { bindingMetadata: script.bindings } }).errors, [], path)
  }
})

test('each flow is one labelled group of radios on the laboratory page', () => {
  assert.match(setting, /<fieldset\s+v-for="flow in flows"[\s\S]*?:disabled="!settings\.can_manage \|\| form\.processing"/)
  assert.match(setting, /<legend class="pl-chain-flow-title">\s*<span>\{\{ flow\.title \}\}<\/span>/)
  assert.match(setting, /<RadioInput\s+:model-value="form\.flows\[flow\.key\]"\s+:value="option\.value"\s+:name="`\$\{id\}-\$\{flow\.key\}`"/)
  assert.match(setting, /v-for="option in flow\.options"/)
  assert.match(setting, /v-for="\(step, index\) in option\.steps"/)
  assert.match(setting, /Em vigor/)
  assert.match(labPage, /<LaboratoryApprovalChain v-if="approvalFlows" :lab="lab" :settings="approvalFlows" \/>/)
  assert.match(css, /\.pl-chain-flow \+ \.pl-chain-flow \{ padding-top: 20px; border-top: 1px solid var\(--pl-line\); \}/)
})

test('each choice is shown as the sign-offs its record will carry', () => {
  assert.match(setting, /\{\{ flow\.record \}\} · \{\{ signoffs\(flow\)\.length \}\}/)
  assert.match(setting, /:data-signoff="signoff\.key"/)
  assert.match(setting, /\{\{ signoff\.line \}\}[\s\S]*?\{\{ signoff\.role \}\}/)
  // Sign-offs slide to their new places with Motion's FLIP helper and a new one arrives.
  assert.match(setting, /import \{ animateEntrance, animateReflow \} from '@\/Support\/motion'/)
  assert.match(setting, /await animateReflow\(boxes,/)
  assert.match(setting, /animateEntrance\(box, \{ y: 6 \}\)/)
  assert.match(css, /\.pl-chain-signature \{ display: grid; gap: 2px; width: 11rem; \}/)
})

test('saving needs a change and each flow says what happens to records in progress', () => {
  assert.match(setting, /form\.put\(route\('lab-approval-chain\.update', props\.lab\.id\)/)
  assert.match(setting, /const form = useForm\(\{ flows: inForce\(\) \}\)/)
  assert.match(setting, /:disabled="!changed \|\| form\.processing"/)
  assert.match(setting, /<p :id="`\$\{id\}-\$\{flow\.key\}-note`" class="pl-chain-note">\{\{ flow\.note \}\}<\/p>/)
  assert.match(setting, /Só quem gere as definições deste laboratório pode alterar os fluxos\./)
  assert.match(routes, /Route::put\('\/laboratory-approval-chain\/\{lab\}', \[LaboratoryApprovalChainController::class, 'update'\]\)->name\('lab-approval-chain\.update'\)/)
})

test('a two-step laboratory verifies and closes a non-conformity in one step', () => {
  assert.match(lifecycle, /const verificationCloses = computed\(\(\) => props\.closureSteps === 2\)/)
  assert.match(lifecycle, /verify: verificationCloses\.value \? 'Verificar e encerrar' : 'Verificar resolução'/)
  assert.match(lifecycle, /verificationCloses\.value \? 'Resolução → Verificação e encerramento' : 'Resolução → Verificação → Encerramento'/)
  assert.match(lifecycle, /if \(entry\.action === 'verify'\) return entry\.to === 'closed' \? 'Verificar e encerrar' : 'Verificar resolução'/)
  assert.match(lifecycle, /if \(summary\.value\.failed\) return 'Devolver a tratamento'/)
  assert.match(nonConformityPage, /<NonConformityLifecycle ref="lifecycle" :plan="plan" :quality-source="qualitySource" :record="nonConformity" :can="can" :closure-steps="closureSteps" \/>/)
})

test('with two approvals a need is reviewed first and a different person approves it', () => {
  assert.match(needPage, /const isReview = computed\(\(\) => props\.approvalFlow\.decision === 'review'\)/)
  assert.match(needPage, /isReview \? 'Revisão das quantidades' : isFinalApproval \? 'Aprovação final' : 'Decisão de aprovação'/)
  assert.match(needPage, /isReview \? 'Registar revisão' : 'Aprovar'/)
  assert.match(needPage, /Reviu esta necessidade\. A aprovação final cabe a outra pessoa\./)
  assert.match(needPage, /:max="decisionLimit\(itemRows\[index\]\)"/)
  assert.match(needPage, /hasReviewStep\.value \? \['submitted', 'reviewed', 'approved', 'ordered', 'fulfilled'\]/)
  assert.match(needsList, /\{ key: 'reviewed', label: 'Aprovação final', value: statusCount\('reviewed'\)/)
})

test('a laboratory without verification has no verification queue, step or count', () => {
  assert.match(queues, /approval_stages: \{\s*type: Array,\s*default: \(\) => \["analyze", "verify", "approve"\],/)
  assert.match(queues, /\]\.filter\(\(item\) => item\.value !== "verify" \|\| props\.approval_stages\.includes\("verify"\)\)\)/)
  assert.match(workflow, /const requiresVerification = computed\(\(\) => props\.approval_stages\.includes\("verify"\)\)/)
  assert.match(workflow, /\]\.filter\(\(step\) => step\.key !== "verify" \|\| requiresVerification\.value\)/)
  assert.match(workflow, /\.\.\.\(requiresVerification\.value \? \[\{\s*label: "Por verificar"/)
})

test('an approval starts from the verified value, or from the value entered when nobody verified it', () => {
  assert.match(review, /return isApproval\.value && !wasVerified\(result\) \? result\.inserted_value : result\[sourceField\.value\]/)
  assert.match(review, /return isApproval\.value && wasVerified\(result\) \? "Verificado" : "Inserido"/)
  assert.match(review, /<p class="ds-table-heading">\{\{ sourceLabel\(result\) \}\}<\/p>/)
})
