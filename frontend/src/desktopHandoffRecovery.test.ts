import { describe, expect, it, vi } from 'vitest';
import { clearRememberedDesktopDeviceId, LAST_DESKTOP_DEVICE_ID_KEY } from './desktopHandoffRecovery';

describe('stale desktop handoff recovery', () => {
  it('clears only the remembered device that returned not found', () => {
    const storage = {
      getItem: vi.fn().mockReturnValue('42'),
      removeItem: vi.fn(),
    };

    expect(clearRememberedDesktopDeviceId(storage, 42)).toBe(true);
    expect(storage.getItem).toHaveBeenCalledWith(LAST_DESKTOP_DEVICE_ID_KEY);
    expect(storage.removeItem).toHaveBeenCalledWith(LAST_DESKTOP_DEVICE_ID_KEY);
  });

  it('preserves another active device selection', () => {
    const storage = {
      getItem: vi.fn().mockReturnValue('43'),
      removeItem: vi.fn(),
    };

    expect(clearRememberedDesktopDeviceId(storage, 42)).toBe(false);
    expect(storage.removeItem).not.toHaveBeenCalled();
  });

  it('does not clear storage without a valid failed device id', () => {
    const storage = { getItem: vi.fn(), removeItem: vi.fn() };

    expect(clearRememberedDesktopDeviceId(storage)).toBe(false);
    expect(storage.getItem).not.toHaveBeenCalled();
    expect(storage.removeItem).not.toHaveBeenCalled();
  });
});
