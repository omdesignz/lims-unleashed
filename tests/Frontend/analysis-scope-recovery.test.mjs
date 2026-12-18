import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
const filename = 'resources/js/Pages/Analysis/ScopeBlocked.vue'
const source = readFileSync(filename, 'utf8')
test('blocked scope recovery compiles and requires explicit qualified confirmation', () => {
  const { descriptor, errors } = parse(source, { filename })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: filename })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename }).errors, [])
  const submitSource = descriptor.scriptSetup.content.slice(descriptor.scriptSetup.content.indexOf('function submit()'))
  let submitted = 0
  const form = { confirmation: false, processing: false, post() { submitted++ } }
  const props = { can_regularize: false, analysis: { id: 1 } }
  const submit = new Function('form', 'props', 'route', `${submitSource}; return submit;`)(form, props, () => '/regularize')
  submit(); assert.equal(submitted, 0)
  props.can_regularize = true; submit(); assert.equal(submitted, 0)
  form.confirmation = true; submit(); assert.equal(submitted, 1)
  form.processing = true; submit(); assert.equal(submitted, 1)
})
