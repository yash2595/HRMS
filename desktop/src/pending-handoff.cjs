async function consumePendingHandoff(response, sessionBound, lifecycle) {
  const code = response?.pending_handoff_code;
  if (sessionBound || typeof code !== 'string' || !/^[a-f0-9]{64}$/.test(code)) return false;
  const result = await lifecycle.handle(`eevworkforce://session/start?handoff=${code}`);
  return result.status === 'started';
}

module.exports = { consumePendingHandoff };
