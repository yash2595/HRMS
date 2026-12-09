const DEFAULT_IDLE_THRESHOLD_SECONDS = 5 * 60;

function classifyInactivity(idleSeconds, thresholdSeconds = DEFAULT_IDLE_THRESHOLD_SECONDS, { screenLocked = false, suspended = false } = {}) {
  if (screenLocked || suspended || !Number.isFinite(idleSeconds) || !Number.isInteger(thresholdSeconds)
    || thresholdSeconds < 1 || idleSeconds < 0) return 'unknown';
  return idleSeconds >= thresholdSeconds ? 'idle' : 'active';
}

module.exports = { DEFAULT_IDLE_THRESHOLD_SECONDS, classifyInactivity };
