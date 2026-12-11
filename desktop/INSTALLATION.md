# EEV Workforce Desktop installation

## Local review build

The local review installer is named `EEV-Workforce-Setup-LOCAL-REVIEW-UNSIGNED.exe`. It installs per user, registers `eevworkforce://`, and includes the desktop runtime. Review builds use a separate Windows app identity and data profile from production. The review runtime uses `http://127.0.0.1:8001`; rebuild with `EEV_API_BASE_URL` for a different local port. It is unsigned and has no automatic update source. Windows may show its normal publisher or reputation warning; do not bypass Windows security prompts. Use it only for local development review, never for employee distribution.

The review build accepts HTTP only for `localhost`, `127.0.0.1`, or `[::1]`. The Laravel API also requires `APP_ENV=local` and `EEV_DESKTOP_ALLOW_LOOPBACK_HTTP=true`. After changing `.env`, run `php artisan config:clear` and restart the Laravel API so the middleware sees the new local-review setting. Production always requires HTTPS.

Employees download the installer from the HRMS sign-in page, choose the per-user install option, then sign in and use the existing one-time desktop pairing prompt. Later sign-ins can launch the companion using the existing `eevworkforce://` session handoff. Pairing credentials remain in Windows-protected storage.

## Production release requirements

Production builds use versioned releases and the exact `EEV-Workforce-Setup.exe` filename. The Render API origin defaults to `https://eev-workforce-api.onrender.com`. The update feed defaults to the latest GitHub Release. A trusted Windows code-signing certificate and matching `EEV_DESKTOP_PUBLISHER_NAME` are still required; the build fails closed without them. The installer and updates must be signed by the same publisher. The manual `desktop-windows-release` GitHub Actions workflow verifies the signature before publishing a release. After publication, set Render's `VITE_EEV_DESKTOP_DOWNLOAD_URL` to `https://github.com/yash2595/HRMS/releases/latest/download/EEV-Workforce-Setup.exe`. Until then, the portal intentionally has no installer link and will not distribute the unsigned review artifact.

Production and local review builds use separate Windows data folders so a local test credential cannot block a production employee pairing. Existing review data is left intact and is not copied into production.

A valid signature identifies the publisher and protects the installer from unnoticed changes; it does not guarantee that a brand-new release will immediately have enough Microsoft SmartScreen reputation to suppress every first-download prompt. Keep the same trusted publisher identity across releases and publish only after signature verification.
