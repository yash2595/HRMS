const assert = require('node:assert/strict');
const test = require('node:test');
const { connectionPresentation } = require('../src/companion-display.cjs');

test('paired device without a browser session is shown as awaiting sign-in, not offline', () => {
  assert.deepEqual(connectionPresentation({ paired: true, sessionBound: false, networkState: 'offline' }), {
    heading: 'Paired; awaiting browser sign-in',
    detail: 'Sign in to the EEV portal with this employee account, allow the session link, then clock in and select System Work.',
    pill: 'Awaiting sign-in',
    activityHint: 'Waiting for portal sign-in',
    syncHint: 'No session linked; activity collection has not started.',
  });
});

test('linked session without a server lease explains that System Work authorization is needed', () => {
  const view = connectionPresentation({ paired: true, sessionBound: true, eligible: false, networkState: 'online' });
  assert.equal(view.heading, 'Browser session linked; collection paused');
  assert.equal(view.pill, 'Waiting for System Work');
  assert.equal(view.activityHint, 'Waiting for System Work authorization');
  assert.equal(view.syncHint, 'Connected to server');
});

test('tracking and system security states take precedence over connection guidance', () => {
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, tracking: true, state: 'active' }).pill, 'Active (Input observed)');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, suspended: true }).pill, 'System suspended');
  assert.equal(connectionPresentation({ paired: true, sessionBound: true, screenLocked: true }).pill, 'Screen locked');
});
