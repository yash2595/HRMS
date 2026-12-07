const pairingSection = document.querySelector('#pairing');
const deviceControls = document.querySelector('#device-controls');
const errorBox = document.querySelector('#error');
let currentStatus;

function render(status) {
  currentStatus = status;
  document.querySelector('#status-heading').textContent = status.tracking
    ? (status.state === 'idle' ? 'Authorized: no recent input' : 'Authorized: recent input observed')
    : status.paired ? status.sessionBound ? 'Browser session linked; collection paused' : 'Paired; awaiting browser sign-in' : 'Not paired';
  document.querySelector('#status-detail').textContent = status.tracking
    ? `Connection ${status.networkState}; server authorization expires ${status.authorizedUntilUtc ?? 'soon'}.`
    : status.suspended ? 'System is suspended; activity is not classified.'
      : status.screenLocked ? 'Screen is locked; activity is not classified.'
      : status.paired ? status.sessionBound ? 'No active server-authorized System Work collection is running.' : 'Sign in through the HRMS to link this desktop session.'
          : 'Pair this device with your existing HRMS account.';
  document.querySelector('#status-message').textContent = status.lastMessage ?? '';
  document.querySelector('#device-uuid').textContent = status.deviceUuid ?? 'Unavailable';
  document.querySelector('#paired-device-id').textContent = status.deviceId ?? '';
  document.querySelector('#idle-threshold').value = status.idleThresholdSeconds;
  document.querySelector('#sample-interval').value = status.sampleIntervalSeconds;
  document.querySelector('#encryption-warning').hidden = status.credentialEncryptionAvailable;
  pairingSection.hidden = status.paired;
  deviceControls.hidden = !status.paired;
  document.querySelector('#pause-collection').textContent = status.collectionPaused ? 'Resume collection' : 'Pause collection';
  const update = status.update ?? { status: 'unavailable' };
  const updateStatus = document.querySelector('#update-status');
  const downloadUpdate = document.querySelector('#download-update');
  const installUpdate = document.querySelector('#install-update');
  updateStatus.textContent = update.status === 'available' ? `Signed update ${update.version ?? ''} is available.`
    : update.status === 'downloading' ? `Downloading signed update (${Math.round(update.percent ?? 0)}%).`
      : update.status === 'downloaded' ? `Signed update ${update.version ?? ''} is ready. Sign out before installing.`
        : update.status === 'current' ? 'This desktop has the latest available version.'
          : update.status === 'checking' ? 'Checking for a signed update…'
            : update.status === 'review' ? 'Local review build. Signed updates are disabled; install a production-signed release to receive updates.'
              : 'Signed update status is not available.';
  document.querySelector('#check-updates').hidden = update.status === 'review';
  downloadUpdate.hidden = update.status !== 'available';
  downloadUpdate.disabled = update.status !== 'available';
  installUpdate.hidden = update.status !== 'downloaded';
  installUpdate.disabled = update.status !== 'downloaded' || status.sessionBound || status.tracking;
  const pill = document.querySelector('#state-pill');
  pill.textContent = status.suspended ? 'System unavailable'
    : status.screenLocked ? 'Screen locked'
      : status.tracking ? status.state === 'idle' ? 'No input observed' : 'Input observed'
        : status.networkState === 'offline' ? 'Offline / bounded' : 'Paused';
  pill.className = status.tracking ? 'pill active' : 'pill';

  const tbody = document.querySelector('#intervals');
  tbody.replaceChildren();
  if (status.recentIntervals.length === 0) {
    const row = tbody.insertRow();
    const cell = row.insertCell(); cell.colSpan = 4; cell.textContent = 'No local intervals recorded.';
    return;
  }
  for (const item of status.recentIntervals) {
    const row = tbody.insertRow();
    const state = item.state === 'active' ? 'Input observed' : 'No input observed';
    const duration = item.duration_seconds === null ? 'In progress' : `${item.duration_seconds} sec`;
    for (const value of [state, item.started_at_utc, duration, item.sync_state === 'synced' ? 'Acknowledged' : 'Pending']) {
      row.insertCell().textContent = String(value);
    }
  }
}

async function run(action) {
  errorBox.hidden = true;
  try { render(await action()); }
  catch (error) {
    errorBox.textContent = error instanceof Error ? error.message : 'Action failed.';
    errorBox.hidden = false;
  }
}

document.querySelector('#pause-collection').addEventListener('click', () => run(() => window.workModeDesktop.setPaused(!currentStatus?.collectionPaused)));
document.querySelector('#revoke-device').addEventListener('click', () => {
  if (window.confirm('Revoke this desktop credential? Local history will be preserved.')) run(() => window.workModeDesktop.revoke());
});
document.querySelector('#save-settings').addEventListener('click', () => run(() => window.workModeDesktop.setSettings({
  idleThresholdSeconds: document.querySelector('#idle-threshold').value,
  sampleIntervalSeconds: document.querySelector('#sample-interval').value,
})));
document.querySelector('#check-updates').addEventListener('click', () => run(() => window.workModeDesktop.checkForUpdates()));
document.querySelector('#download-update').addEventListener('click', () => run(() => window.workModeDesktop.downloadUpdate()));
document.querySelector('#install-update').addEventListener('click', () => run(() => window.workModeDesktop.installUpdate()));
window.workModeDesktop.subscribe(render);
window.workModeDesktop.getStatus().then(render).catch(() => {});
