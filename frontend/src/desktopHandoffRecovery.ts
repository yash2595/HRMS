export const LAST_DESKTOP_DEVICE_ID_KEY = 'eev.desktop.companion.last_device_id.v1';

export function clearRememberedDesktopDeviceId(
  storage: Pick<Storage, 'getItem' | 'removeItem'>,
  staleDeviceId?: number,
): boolean {
  if (typeof staleDeviceId !== 'number' || !Number.isInteger(staleDeviceId) || staleDeviceId <= 0) return false;

  try {
    const remembered = Number(storage.getItem(LAST_DESKTOP_DEVICE_ID_KEY));
    if (remembered !== staleDeviceId) return false;
    storage.removeItem(LAST_DESKTOP_DEVICE_ID_KEY);
    return true;
  } catch {
    return false;
  }
}
