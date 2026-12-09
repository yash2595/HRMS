const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { CredentialStore } = require('../src/credential-store.cjs');
const { DesktopApiClient } = require('../src/desktop-api-client.cjs');
const { loadOrCreateDeviceUuid } = require('../src/device-identity.cjs');
const { ActivityStore } = require('../src/activity-store.cjs');

function temporaryDirectory(prefix) {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

test('credentials are encrypted at rest and decryption stays in the main process module', () => {
  const directory = temporaryDirectory('eev-credential-store-');
  const filePath = path.join(directory, 'desktop-credentials.bin');
  const safeStorage = {
    isEncryptionAvailable: () => true,
    encryptString: (value) => Buffer.from(`protected:${Buffer.from(value).toString('base64')}`),
    decryptString: (value) => Buffer.from(value.toString().slice('protected:'.length), 'base64').toString('utf8'),
  };
  try {
    const store = new CredentialStore({ safeStorage, filePath });
    const credentials = { version: 1, deviceId: 4, accessToken: 'private-token-value' };
    store.save(credentials);
    assert.equal(fs.readFileSync(filePath, 'utf8').includes(credentials.accessToken), false);
    assert.deepEqual(store.load(), credentials);
    store.clear();
    assert.equal(store.load(), null);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('credential storage fails closed when OS encryption is unavailable', () => {
  const directory = temporaryDirectory('eev-credential-unavailable-');
  try {
    const store = new CredentialStore({ safeStorage: { isEncryptionAvailable: () => false }, filePath: path.join(directory, 'credentials') });
    assert.throws(() => store.save({ accessToken: 'secret' }), /encryption is unavailable/);
    assert.equal(fs.existsSync(path.join(directory, 'credentials')), false);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('API client rejects non-HTTPS, URL credentials, query strings and custom paths', () => {
  for (const url of ['http://hrms.example', 'https://user:pass@hrms.example', 'https://hrms.example?x=1', 'https://hrms.example/prefix']) {
    assert.throws(() => new DesktopApiClient(url));
  }
});

test('loopback HTTP is available only when a review build explicitly enables it', () => {
  assert.throws(() => new DesktopApiClient('http://127.0.0.1:8000'));
  assert.throws(() => new DesktopApiClient('http://hrms.example.test', { allowLoopbackHttp: true }));
  assert.throws(() => new DesktopApiClient('http://127.0.0.1:8000/api', { allowLoopbackHttp: true }));
  assert.equal(new DesktopApiClient('http://127.0.0.1:8000', { allowLoopbackHttp: true }).origin, 'http://127.0.0.1:8000');
  assert.equal(new DesktopApiClient('https://hrms.example.test', { allowLoopbackHttp: true }).origin, 'https://hrms.example.test');
});

test('API requests require HTTPS and refuse redirects while keeping bearer token out of payload', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (url, options) => {
      request = { url, options };
      return { ok: true, json: async () => ({ data: { accepted_event_uuids: [] } }) };
    },
  });
  await client.heartbeat('not-renderer-visible', 'unknown', '2026-12-02T09:00:00.000Z', 17);
  assert.equal(request.url, 'https://hrms.example.test/api/v1/desktop/heartbeat');
  assert.equal(request.options.redirect, 'error');
  assert.equal(request.options.headers.Authorization, 'Bearer not-renderer-visible');
  assert.equal(request.options.body.includes('not-renderer-visible'), false);
  assert.deepEqual(JSON.parse(request.options.body), {
    activity_state: 'unknown', client_time_utc: '2026-12-02T09:00:00.000Z', system_access_session_id: 17,
  });
  assert.ok(request.options.signal);
});

test('desktop heartbeat sends office location only after explicit sharing is enabled', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (_url, options) => {
      request = options;
      return { ok: true, json: async () => ({ data: {} }) };
    },
  });
  await client.heartbeat('device-token', 'system_active', '2026-12-09T09:00:00.000Z', 17);
  assert.equal('location_sample' in JSON.parse(request.body), false);
  assert.equal('location_sharing_enabled' in JSON.parse(request.body), false);

  const sample = {
    latitude: 28.6,
    longitude: 77.2,
    accuracy_meters: 25,
    captured_at_utc: '2026-12-09T09:00:00.000Z',
  };
  await client.heartbeat('device-token', 'system_active', '2026-12-09T09:00:15.000Z', 17, {
    locationSharingEnabled: true,
    locationSample: sample,
  });
  assert.deepEqual(JSON.parse(request.body).location_sample, sample);
  assert.equal(JSON.parse(request.body).location_sharing_enabled, true);
});

test('pairing enrollment is exchanged only with the configured HTTPS origin', async () => {
  let request;
  const client = new DesktopApiClient('https://hrms.example.test', {
    fetchImpl: async (url, options) => {
      request = { url, options };
      return { ok: true, json: async () => ({ data: { device_id: 7, access_token: 'token' } }) };
    },
  });
  await client.consumeEnrollment('a'.repeat(64), '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da');
  assert.equal(request.url, 'https://hrms.example.test/api/v1/desktop/enrollments/consume');
  assert.equal(request.options.redirect, 'error');
  assert.deepEqual(JSON.parse(request.options.body), {
    pairing_code: 'a'.repeat(64), client_device_uuid: '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da',
  });
});

test('device identity remains stable between launches', () => {
  const directory = temporaryDirectory('eev-device-id-');
  const identityPath = path.join(directory, 'device-id.txt');
  try {
    const first = loadOrCreateDeviceUuid(identityPath);
    const second = loadOrCreateDeviceUuid(identityPath);
    assert.match(first, /^[0-9a-f-]{36}$/i);
    assert.equal(second, first);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('offline batches are capped at fifty records without dropping later records', () => {
  const directory = temporaryDirectory('eev-local-batches-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-1', expires_at_utc: '2026-12-02T09:05:00.000Z' };
    for (let index = 0; index < 55; index += 1) {
      const sessionRef = `session-${index}`;
      store.start({ sessionRef, state: 'active', startedAt: '2026-12-02T09:00:00.000Z', authorization: {
        serverSessionId: '50', workModeIntervalId: '20', offlineLease: lease,
      } });
      store.end(sessionRef, '2026-12-02T09:00:01.000Z', 'test');
    }
    const batches = store.pendingBatches(50);
    assert.deepEqual(batches.map((batch) => batch.length), [50, 5]);
    assert.equal(batches.flat().length, 55);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('loopback HTTP is permitted only for local loopback origins when explicitly enabled', () => {
  assert.throws(() => new DesktopApiClient('http://127.0.0.1:8000'));
  assert.throws(() => new DesktopApiClient('http://hrms.example', { allowLoopbackHttp: true }));
  const localClient = new DesktopApiClient('http://127.0.0.1:8000', { allowLoopbackHttp: true, fetchImpl: async () => ({ ok: true }) });
  assert.equal(localClient.origin, 'http://127.0.0.1:8000');
});

test('todaySummary aggregates active, idle, productivity, and sync counts accurately', () => {
  const directory = temporaryDirectory('eev-summary-');
  const store = new ActivityStore(path.join(directory, 'activity.sqlite'));
  try {
    const lease = { lease_id: 'lease-sum', expires_at_utc: '2026-12-07T12:00:00.000Z' };
    store.start({
      sessionRef: 's-1', state: 'active', connectivityState: 'connected',
      startedAt: '2026-12-07T09:00:00.000Z',
      authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
    });
    store.end('s-1', '2026-12-07T09:03:00.000Z', 'idle_transition');
    store.start({
      sessionRef: 's-1', state: 'idle', connectivityState: 'connected',
      startedAt: '2026-12-07T09:03:00.000Z',
      authorization: { serverSessionId: '10', workModeIntervalId: '20', offlineLease: lease },
    });
    store.end('s-1', '2026-12-07T09:04:00.000Z', 'active_transition');
    const summary = store.todaySummary('2026-12-07T00:00:00.000Z');
    assert.equal(summary.activeSeconds, 180);
    assert.equal(summary.idleSeconds, 60);
    assert.equal(summary.pendingCount, 2);
    assert.equal(summary.syncedCount, 0);
    assert.equal(summary.productivityPercent, 75);
  } finally {
    store.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});
