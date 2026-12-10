const test = require('node:test');
const assert = require('node:assert/strict');
const { consumePendingHandoff } = require('../src/pending-handoff.cjs');

test('paired desktop automatically consumes a matching server handoff once', async () => {
  const code = 'a'.repeat(64);
  const calls = [];
  const lifecycle = { handle: async (url) => { calls.push(url); return { status: 'started' }; } };
  assert.equal(await consumePendingHandoff({ pending_handoff_code: code }, false, lifecycle), true);
  assert.deepEqual(calls, [`eevworkforce://session/start?handoff=${code}`]);
  assert.equal(await consumePendingHandoff({ pending_handoff_code: code }, true, lifecycle), false);
  assert.equal(await consumePendingHandoff({ pending_handoff_code: 'invalid' }, false, lifecycle), false);
  assert.equal(await consumePendingHandoff({}, false, lifecycle), false);
  assert.equal(calls.length, 1);
});
