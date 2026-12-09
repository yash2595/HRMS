import { describe, expect, it } from 'vitest';

type DesktopReadinessState = 'connected' | 'stale' | 'expired_link' | 'not_registered';

function resolveDesktopHeaderLabel(connected: boolean, state: DesktopReadinessState): string {
  if (connected) return 'Connected';
  if (state === 'expired_link') return 'Session Link Expired';
  if (state === 'stale') return 'Heartbeat Stale';
  if (state === 'not_registered') return 'Not Registered';
  return 'Disconnected';
}

function isClockInDisabled(activityMode: 'SYSTEM_WORK' | 'NON_SYSTEM_WORK', desktopReady: boolean): boolean {
  return activityMode === 'SYSTEM_WORK' && !desktopReady;
}

describe('Desktop Sync UI State & Clock-in Guard', () => {
  it('agrees across all 4 readiness states without claiming Ready / Synced when disconnected', () => {
    expect(resolveDesktopHeaderLabel(true, 'connected')).toBe('Connected');
    expect(resolveDesktopHeaderLabel(false, 'expired_link')).toBe('Session Link Expired');
    expect(resolveDesktopHeaderLabel(false, 'stale')).toBe('Heartbeat Stale');
    expect(resolveDesktopHeaderLabel(false, 'not_registered')).toBe('Not Registered');
  });

  it('disables Clock in for SYSTEM_WORK when desktop is not ready and enables it when connected or NON_SYSTEM_WORK', () => {
    expect(isClockInDisabled('SYSTEM_WORK', false)).toBe(true);
    expect(isClockInDisabled('SYSTEM_WORK', true)).toBe(false);
    expect(isClockInDisabled('NON_SYSTEM_WORK', false)).toBe(false);
    expect(isClockInDisabled('NON_SYSTEM_WORK', true)).toBe(false);
  });
});
