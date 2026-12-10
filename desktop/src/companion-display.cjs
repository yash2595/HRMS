function connectionPresentation(status = {}) {
  const paired = status.paired === true;
  const sessionBound = status.sessionBound === true;
  const tracking = status.tracking === true;
  const waitingForSignIn = paired && !sessionBound;
  const detectedIdle = status.inputState === 'idle';

  const heading = tracking
    ? (status.state === 'idle' ? 'Idle · No recent input' : 'Active · Keyboard/mouse input observed')
    : waitingForSignIn ? (detectedIdle ? 'Idle detected · work session not linked' : 'Paired; awaiting browser sign-in')
      : paired ? 'Browser session linked; collection paused' : 'Not paired';
  const detail = status.suspended ? 'System is suspended; activity is not classified.'
    : status.screenLocked ? 'Screen is locked; activity is not classified.'
      : tracking ? `Server ${status.networkState}; authorization window expires ${status.authorizedUntilUtc ?? 'soon'}.`
        : waitingForSignIn ? 'This computer can detect idle input, but work time cannot be recorded until this employee’s portal session is linked and System Work is authorized. Open the portal and connect this desktop.'
          : paired ? 'Waiting for active System Work check-in or resume from break.'
            : 'Pair this device with your HRMS portal account below.';
  const pill = status.suspended ? 'System suspended'
    : status.screenLocked ? 'Screen locked'
      : tracking ? (status.state === 'idle' ? 'Idle (No input)' : 'Active (Input observed)')
        : waitingForSignIn ? (detectedIdle ? 'Idle · not recorded' : 'Awaiting sign-in')
          : sessionBound && status.networkState === 'offline' ? 'Offline / paused'
            : sessionBound ? 'Waiting for System Work' : 'Not paired';
  const activityHint = !sessionBound ? 'Waiting for portal sign-in'
    : status.eligible ? 'Input observed today' : 'Waiting for System Work authorization';
  const syncHint = !sessionBound ? 'No session linked; activity collection has not started.'
    : Number(status.stats?.rejectedCount ?? 0) > 0 ? `${status.stats.rejectedCount} rejected; retained locally for review`
      : status.networkState === 'online' ? 'Connected to server' : 'Offline / queued safely';

  return { heading, detail, pill, activityHint, syncHint };
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { connectionPresentation };
}
