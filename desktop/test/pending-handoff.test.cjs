const test = require('node:test');
const assert = require('node:assert/strict');
const { consumePendingHandoff } = require('../src/pending-handoff.cjs');

test('paired desktop consumes a server handoff even when its locally stored session is stale', async () => {
  const code = 'a'.repeat(64);
  const calls = [];
  const lifecycle = { handle: async (url) => { calls.push(url); return { status: 'started' }; } };
  assert.equal(await consumePendingHandoff({ pending_handoff_code: code }, lifecycle), true);
  assert.deepEqual(calls, [`eevworkforce://session/start?handoff=${code}`]);
  assert.equal(await consumePendingHandoff({ pending_handoff_code: 'invalid' }, lifecycle), false);
  assert.equal(await consumePendingHandoff({}, lifecycle), false);
  assert.equal(calls.length, 1);
});
