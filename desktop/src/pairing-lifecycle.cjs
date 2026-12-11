const { DEVICE_UUID } = require('./deep-link.cjs');

class DesktopPairingLifecycle {
  constructor({ api, getCredentials, setCredentials, clearCredentials, credentialStore, saveCredentials, persistDeviceUuid, now = Date.now }) {
    this.api = api;
    this.getCredentials = getCredentials;
    this.setCredentials = setCredentials;
    this.clearCredentials = clearCredentials ?? (() => {
      this.setCredentials(null);
      this.credentialStore?.clear?.();
    });
    this.credentialStore = credentialStore;
    this.saveCredentials = saveCredentials;
    this.persistDeviceUuid = persistDeviceUuid;
    this.now = now;
    this.inFlight = false;
  }

  async pair(pairingCode, clientDeviceUuid) {
    if (this.inFlight) return { status: 'already_pairing' };
    this.inFlight = true;
    try {
      const existing = this.getCredentials();
      const existingExpiry = Date.parse(existing?.credentialExpiresAtUtc ?? '');
      if (existing?.accessToken) {
        if (existing.credentialExpiresAtUtc && Number.isFinite(existingExpiry) && existingExpiry <= this.now()) {
          this.clearCredentials();
        } else {
          // A locally stored token can outlive a server-side device revocation.
          // Verify it before deciding this app is still paired, otherwise a revoked
          // install can never consume the employee's newly issued pairing link.
          try {
            const active = await this.api.me(existing.accessToken);
            const serverExpiry = Date.parse(active?.credential_expires_at_utc ?? '');
            if (active?.status === 'active'
              && Number(active.device_id) === Number(existing.deviceId)
              && Number.isFinite(serverExpiry)
              && serverExpiry > this.now()) {
              return { status: 'already_paired' };
            }
            return { status: 'verification_unavailable' };
          } catch (error) {
            if (error?.status === 401) {
              this.clearCredentials();
            } else {
              return { status: 'verification_unavailable' };
            }
          }
        }
      }
      if (typeof pairingCode !== 'string' || !/^[a-f0-9]{64}$/i.test(pairingCode)
        || typeof clientDeviceUuid !== 'string' || !DEVICE_UUID.test(clientDeviceUuid)) return { status: 'invalid_link' };
      if (!this.credentialStore?.available()) return { status: 'encryption_unavailable' };

      let issuedToken;
      try {
        const clientUuid = clientDeviceUuid.toLowerCase();
        const result = await this.api.consumeEnrollment(pairingCode.toLowerCase(), clientUuid);
        if (typeof result?.access_token === 'string') issuedToken = result.access_token;
        const expiresAt = Date.parse(result?.expires_at_utc ?? '');
        if (typeof result?.access_token !== 'string' || !/^\d+\|[\x21-\x7E]{32,512}$/.test(result.access_token)
          || !Number.isInteger(Number(result?.device_id)) || Number(result.device_id) < 1
          || !Number.isFinite(expiresAt) || expiresAt <= this.now()) throw new Error('Invalid enrollment response.');

        const persistedUuid = this.persistDeviceUuid(clientUuid);
        if (persistedUuid !== clientUuid) throw new Error('Device identity persistence failed.');
        this.setCredentials({
          version: 1,
          deviceId: Number(result.device_id),
          accessToken: result.access_token,
          credentialExpiresAtUtc: result.expires_at_utc,
          clientDeviceUuid: clientUuid,
          offlineAuthorization: null,
        });
        this.saveCredentials();
        return { status: 'paired', deviceId: Number(result.device_id) };
      } catch {
        this.setCredentials(null);
        if (issuedToken) {
          try { await this.api.revoke(issuedToken); } catch {}
        }
        return { status: 'failed' };
      }
    } finally {
      this.inFlight = false;
    }
  }
}

module.exports = { DesktopPairingLifecycle };
