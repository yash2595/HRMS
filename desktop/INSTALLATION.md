# EEV Workforce Desktop installation

## Local review build

The local review installer is named `EEV-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.exe`. It installs per user, registers `eevworkforce://`, and includes the desktop runtime. The current review runtime uses `http://127.0.0.1:8001`; rebuild with `EEV_API_BASE_URL` for a different local port. It is unsigned and has no automatic update source. Windows may show its normal publisher or reputation warning; do not bypass Windows security prompts. Use it only when you trust the source and want to review this local build.

The review build accepts HTTP only for `localhost`, `127.0.0.1`, or `[::1]`. The Laravel API also requires `APP_ENV=local` and `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true`. Production always requires HTTPS.

Employees download the installer from the HRMS sign-in page, choose the per-user install option, then sign in and use the existing one-time desktop pairing prompt. Later sign-ins can launch the companion using the existing `eevworkforce://` session handoff. Pairing credentials remain in Windows-protected storage.

## Production release requirements

Production builds use the exact `EEV-Workforce-Setup.exe` filename. Set `EEV_DESKTOP_BUILD_MODE=production`, `EEV_API_BASE_URL` to the HTTPS API origin, `EEV_DESKTOP_UPDATE_URL` to the HTTPS update feed, `EEV_DESKTOP_PUBLISHER_NAME` to the certificate subject, and `CSC_LINK` or `CSC_NAME` to a trusted Windows code-signing certificate. The installer and updates must be signed by the same trusted publisher. Publish the signed installer at `/downloads/EEV-Workforce-Setup.exe` on the HRMS website and set `VITE_EEV_DESKTOP_DOWNLOAD_URL` to that production asset URL. The portal intentionally has no fallback download: if this setting is absent or points to a review-named artifact, employees will not be sent an unsigned installer.

A valid signature identifies the publisher and protects the installer from unnoticed changes; it does not guarantee that a brand-new release will immediately have enough Microsoft SmartScreen reputation to suppress every first-download prompt. Keep the same trusted publisher identity across releases and publish only after signature verification.
