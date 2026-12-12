# DM-3 — Recette réelle (ADR-967.5)

Date : 2026-12-12 · Serveur de recette : https://localhost:8967 (nginx utilisateur, TLS, clone marqué leezr_recipe_dm3) · Chrome réel, deux processus (opérateur non super_admin avec 2FA, appareil).

| Spec | Résultat |
|---|---|
| tests/e2e/adr9675-device-manager.spec.js | 10/10 |
| tests/e2e/adr9675-device-multitab.spec.js | 5/5 (M5 : 5 acquisitions simultanées du bail) |
| tests/e2e/adr9675-device-real-silence.spec.js | 1/1 (coupure réelle, alerte levée 607 s après, aucune écriture en base) |
| Suite PHP complète | 6062 passés, 0 échec, 13 ignorés |

## Captures

- 01-device-waiting.png
- 02-pair-request.png
- 03-pair-approved.png
- 04-device-connected.png
- 05-fleet-overview.png
- 06-device-sheet.png
- 07-repair-request.png
- 08-device-network-cut.png
- 09-fleet-unstable.png
- 10-fleet-offline.png
- 11-alert-raised.png
- 12-device-reconnected.png
- 13-history-after-reconnection.png
- 14-reader-sheet-no-action.png
- 15-transfer-dialog.png
- 16-transferred.png
- 17-suspended-sheet.png
- 18-device-repair-needed.png
- 19-device-repaired.png
- 20-sheet-after-repair.png
- 21-device-module-off.png
- 22-revoke-dialog.png
- 23-revoked-sheet.png
- 24-device-after-revocation.png
- 25-device-denied.png
- m1-standby-tab.png
- m4-lost-rotation-repair.png
- r1-real-silence-offline.png
- r2-real-silence-device.png
- r3-real-silence-alert.png
- r4-real-silence-history.png
