async function consumePendingHandoff(response, lifecycle) {
  const code = response?.pending_handoff_code;
  // The server only sends this one-time code when the device is not bound to
  // the current browser session. A stale local session ID must not suppress it.
  if (typeof code !== 'string' || !/^[a-f0-9]{64}$/.test(code)) return false;
  const result = await lifecycle.handle(`eevworkforce://session/start?handoff=${code}`);
  return result.status === 'started';
}

module.exports = { consumePendingHandoff };
