const assert = require('node:assert/strict');
const test = require('node:test');
const { DesktopPairingLifecycle } = require('../src/pairing-lifecycle.cjs');

const pairingCode = 'a'.repeat(64);
const deviceUuid = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';
const accessToken = `27|${'Az9b'.repeat(10) + '1234abcd'}`;
const now = Date.parse('2026-12-04T12:00:00.000Z');

function fixture({ response, encryptionAvailable = true, saveError = null, consume } = {}) {
  let credentials = null;
  const calls = { consume: [], revoke: [], persistUuid: [], saved: 0 };
  const lifecycle = new DesktopPairingLifecycle({
    api: {
      async consumeEnrollment(code, uuid) {
        calls.consume.push([code, uuid]);
        return consume ? consume() : response ?? {
          device_id: 9, access_token: accessToken, expires_at_utc: '2027-01-03T12:00:00.000000Z',
        };
      },
      async revoke(token) { calls.revoke.push(token); },
    },
    getCredentials: () => credentials,
    setCredentials: (value) => { credentials = value; },
    credentialStore: { available: () => encryptionAvailable },
    saveCredentials: () => { calls.saved += 1; if (saveError) throw saveError; },
    persistDeviceUuid: (uuid) => { calls.persistUuid.push(uuid); return uuid; },
    now: () => now,
  });
  return { lifecycle, calls, get credentials() { return credentials; }, set credentials(value) { credentials = value; } };
}

test('pairing consumes a single-use enrollment and stores only the device credential payload', async () => {
  const f = fixture();
  assert.deepEqual(await f.lifecycle.pair(pairingCode.toUpperCase(), deviceUuid.toUpperCase()), { status: 'paired', deviceId: 9 });
  assert.deepEqual(f.calls.consume, [[pairingCode, deviceUuid]]);
  assert.deepEqual(f.calls.persistUuid, [deviceUuid]);
  assert.equal(f.credentials.clientDeviceUuid, deviceUuid);
  assert.equal(f.credentials.accessToken, accessToken);
  assert.equal(f.credentials.systemAccessSessionId, undefined);
  assert.equal(f.calls.saved, 1);
  assert.deepEqual(f.calls.revoke, []);

  const sanctumToken = '42|aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789abcd';
  const sanctum = fixture({ response: { device_id: 12, access_token: sanctumToken, expires_at_utc: '2027-01-03T12:00:00.000000Z' } });
  assert.deepEqual(await sanctum.lifecycle.pair(pairingCode, deviceUuid), { status: 'paired', deviceId: 12 });
  assert.equal(sanctum.credentials.accessToken, sanctumToken);
});

test('pairing rejects invalid, expired, repeated and unencrypted enrollment attempts', async () => {
  const f = fixture({ encryptionAvailable: false });
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'encryption_unavailable' });
  assert.deepEqual(await f.lifecycle.pair('bad-code', deviceUuid), { status: 'invalid_link' });
  assert.equal(f.calls.consume.length, 0);
  f.credentials = { accessToken: 'already-paired' };
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'already_paired' });
  const expired = fixture({ response: { device_id: 9, access_token: accessToken, expires_at_utc: '2026-12-04T11:59:59Z' } });
  assert.deepEqual(await expired.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed' });
  assert.deepEqual(expired.calls.revoke, [accessToken]);
});

test('storage failure revokes a newly issued credential and leaves no local token', async () => {
  const f = fixture({ saveError: new Error('store unavailable') });
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'failed' });
  assert.deepEqual(f.calls.revoke, [accessToken]);
  assert.equal(f.credentials, null);
});

test('only one concurrent pairing exchange is allowed per app process', async () => {
  let release;
  const f = fixture({ consume: () => new Promise((resolve) => { release = resolve; }) });
  const pending = f.lifecycle.pair(pairingCode, deviceUuid);
  await new Promise((resolve) => setImmediate(resolve));
  assert.deepEqual(await f.lifecycle.pair(pairingCode, deviceUuid), { status: 'already_pairing' });
  release({ device_id: 9, access_token: accessToken, expires_at_utc: '2027-01-03T12:00:00.000000Z' });
  assert.deepEqual(await pending, { status: 'paired', deviceId: 9 });
});
