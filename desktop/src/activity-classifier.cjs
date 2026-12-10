const DEFAULT_IDLE_THRESHOLD_SECONDS = 5 * 60;

function classifyInactivity(idleSeconds, thresholdSeconds = DEFAULT_IDLE_THRESHOLD_SECONDS, { screenLocked = false, suspended = false } = {}) {
  if (screenLocked || suspended || !Number.isFinite(idleSeconds) || !Number.isInteger(thresholdSeconds)
    || thresholdSeconds < 1 || idleSeconds < 0) return 'unknown';
  return idleSeconds >= thresholdSeconds ? 'idle' : 'active';
}

function estimateClassificationTransitionMs({
  previousState,
  nextState,
  sampledAtMs,
  idleSeconds,
  thresholdSeconds,
  previousSampleAtMs,
}) {
  if (!Number.isFinite(sampledAtMs)) return null;
  let transitionAtMs = sampledAtMs;
  if (Number.isFinite(idleSeconds) && idleSeconds >= 0 && Number.isInteger(thresholdSeconds) && thresholdSeconds > 0) {
    if (previousState === 'active' && nextState === 'idle') {
      transitionAtMs = sampledAtMs - Math.max(0, idleSeconds - thresholdSeconds) * 1000;
    } else if (previousState === 'idle' && nextState === 'active') {
      transitionAtMs = sampledAtMs - idleSeconds * 1000;
    }
  }
  const lowerBound = Number.isFinite(previousSampleAtMs) ? Math.min(sampledAtMs, previousSampleAtMs) : sampledAtMs;
  return Math.max(lowerBound, Math.min(sampledAtMs, transitionAtMs));
}

module.exports = { DEFAULT_IDLE_THRESHOLD_SECONDS, classifyInactivity, estimateClassificationTransitionMs };
