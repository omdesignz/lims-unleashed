import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { asked, outcomeTones, placeholder, programs, states, validityLabel } from '../../resources/js/Support/agents.mjs'
import { areaKeyForPath } from '../../resources/js/Support/navigationAreas.js'

const read = path => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')
const address = 'https://lab.example/mcp'

test('every program gets lines that connect, with the key in place once there is one', () => {
  for (const program of programs) {
    assert.ok(program.text(address).includes(address), program.key)
    assert.ok(program.text(address).includes(`Bearer ${placeholder}`), program.key)
    assert.ok(program.text(address, '7|abc').includes('Bearer 7|abc'), program.key)
    assert.ok(!program.text(address, '7|abc').includes(placeholder), program.key)
  }
  const named = key => programs.find(program => program.key === key).text(address, '7|abc')
  assert.equal(JSON.parse(named('cursor')).mcpServers.gestlab.headers.Authorization, 'Bearer 7|abc')
  assert.equal(JSON.parse(named('vscode')).servers.gestlab.type, 'http')
  assert.match(named('claude-code'), /^claude mcp add --transport http .*"Authorization: Bearer 7\|abc"$/)
})

test('states, outcomes and periods have words', () => {
  assert.deepEqual(Object.keys(states), ['active', 'expired', 'blocked'])
  assert.deepEqual(Object.keys(outcomeTones).sort(), ['done', 'failed', 'refused', 'running'])
  assert.deepEqual([30, 90, 180, 365].map(validityLabel), ['1 mês', '3 meses', '6 meses', '1 ano'])
})

test('a request reads on one line and stays short', () => {
  assert.equal(asked({ type: 'risks', search: '', from: null, filters: { status: 'open' } }), 'type: risks · filters: {"status":"open"}')
  assert.equal(asked(null), '')
  assert.equal(asked({ text: 'a'.repeat(300) }).length, 120)
})

test('the key is shown in the panel that made it and never travels with the page', () => {
  const form = read('Pages/Agents/partials/AccessForm.vue')
  assert.match(form, /useHttp\(/)
  assert.match(form, /já não a pode ver/)
  assert.doesNotMatch(form, /localStorage|sessionStorage|router\./)
  assert.doesNotMatch(read('Pages/Agents/Index.vue'), /access\.key/)
  assert.equal(areaKeyForPath('/agents'), 'admin')
})
