'use strict'

// The deployment checks' own guard (haxtheweb/issues#3466): runs in plain
// node with no browser, so it can run anywhere. A refused address must stop
// a check before it acts.

const test = require('node:test')
const assert = require('node:assert/strict')

function load(envVars) {
  for (const key of ['HAX_DEPLOY_ALLOWED_HOSTS', 'HAX_DEPLOY_ALLOWED_PATH', 'HAX_DEPLOY_WRITE']) {
    delete process.env[key]
  }
  Object.assign(process.env, envVars)
  delete require.cache[require.resolve('./helpers/deploy.cjs')]
  return require('./helpers/deploy.cjs')
}

test('guard: nothing is allowed until hosts are named', () => {
  const deploy = load({})
  assert.match(deploy.refusal('https://dev.example.edu/'), /not set/)
})

test('guard: only the named hosts and path are allowed', () => {
  const deploy = load({ HAX_DEPLOY_ALLOWED_HOSTS: 'dev.example.edu, stage.example.edu', HAX_DEPLOY_ALLOWED_PATH: '/me/' })
  assert.equal(deploy.refusal('https://dev.example.edu/me/sites/e2e1/'), null)
  assert.equal(deploy.refusal('https://stage.example.edu/me/'), null)
  assert.match(deploy.refusal('https://prod.example.edu/me/'), /not on/)
  assert.match(deploy.refusal('https://dev.example.edu/someone-else/'), /outside/)
  assert.match(deploy.refusal('dev.example.edu/me/'), /not a full address/)
  assert.throws(() => deploy.assertAllowed('https://prod.example.edu/me/'), /Stopped before acting/)
})

test('guard: writes need HAX_DEPLOY_WRITE=1 and an e2e site', () => {
  let deploy = load({ HAX_DEPLOY_ALLOWED_HOSTS: 'dev.example.edu' })
  assert.throws(() => deploy.assertWritable('https://dev.example.edu/sites/e2e1/'), /HAX_DEPLOY_WRITE/)
  deploy = load({ HAX_DEPLOY_ALLOWED_HOSTS: 'dev.example.edu', HAX_DEPLOY_WRITE: '1' })
  assert.doesNotThrow(() => deploy.assertWritable('https://dev.example.edu/me/sites/e2e1/'))
  assert.throws(() => deploy.assertWritable('https://dev.example.edu/me/sites/flourish/'), /only sites named e2e/)
  assert.throws(() => deploy.assertWritable('https://prod.example.edu/me/sites/e2e1/'), /Stopped before acting/)
})

test('guard: sites made or archived by name must be e2e*', () => {
  let deploy = load({ HAX_DEPLOY_ALLOWED_HOSTS: 'dev.example.edu' })
  assert.throws(() => deploy.assertWritableName('e2e-ops'), /HAX_DEPLOY_WRITE/)
  deploy = load({ HAX_DEPLOY_ALLOWED_HOSTS: 'dev.example.edu', HAX_DEPLOY_WRITE: '1' })
  assert.doesNotThrow(() => deploy.assertWritableName('e2e-ops-1'))
  assert.throws(() => deploy.assertWritableName('flourish'), /only sites named e2e/)
  assert.throws(() => deploy.assertWritableName(''), /only sites named e2e/)
})
