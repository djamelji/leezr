# M-B — Reverb activation on the existing infrastructure (CC1). PREPARATION ONLY

Status: **prepared, not executed.** Every server step below needs the owner's explicit authorisation. Reverb is **NOT** blocking for PROD (ChatGPT, 2026-12-14). Polling stays the nominal mode and must never regress.

## 0. Infrastructure facts (re-verified 2026-12-14, HTTP only)
- `dev.leezr.com` and `leezr.com` answer `server: Apache`. Same machine (Server1, ISPConfig, Let's Encrypt).
- **Correction of CC2's sheet** (`LC-2-reverb-fiche-deploiement.md`): its steps 3 and 4 assume nginx (`location /app/`, `proxy_read_timeout`, `nginx -t`). The proxy layer is **Apache**: the procedure below replaces those steps.
- `/app/…` currently returns 200 (SPA page), so no WebSocket proxy exists yet. No SPA or Laravel route starts with `/app`, so there is no collision.
- `deploy_release.sh` never restarts Reverb (0 occurrences) and does not install its unit.
- `web3` (DEV vhost user) has no sudo. Installing the unit and reloading Apache need root.
- **An Apache reload is common to DEV and PROD.** It is therefore an intervention on the PROD machine: use a calm window.

## 1. Prerequisites to check (read-only, before any authorisation request)
1. Apache ≥ 2.4.47 (native `upgrade=websocket` on `ProxyPass`), or `mod_proxy_wstunnel` available. Check: `apachectl -v`, `apachectl -M | grep proxy`. Root is needed for `-M` on some setups.
2. A free loopback port (8080 and 8081 are taken on Server1). Check: `ss -ltn`.
3. PHP extensions for Reverb: `pcntl`, plus optionally `ev`/`event` for more than 1000 connections (not needed at our scale).
4. CC2's application prerequisites (`reverb-prereqs-cc2.md`): variable names, auth endpoints, `ShouldBroadcastNow` (no queue), scheduler `cockpit:refresh`.

## 2. Activation on DEV (in order; each step can be rolled back on its own)
| # | Who | Action |
|---|---|---|
| 1 | CC1 (code, no server) | `deploy_release.sh`: if the `leezr-reverb-<env>` unit **exists**, run `reverb:restart` after the switch; otherwise do nothing. Proven on DEV by a normal deployment (unit absent, so no-op). |
| 2 | Owner / root | DEV `.env`: fresh `REVERB_APP_ID/KEY/SECRET` (never shared with PROD), `REVERB_HOST=127.0.0.1`, `REVERB_PORT=<port>`, `REVERB_SCHEME=http`, `REVERB_SERVER_HOST=127.0.0.1`, `REVERB_SERVER_PORT=<port>`, `REVERB_ALLOWED_ORIGINS=dev.leezr.com`, `LIVE_COCKPIT_WS_HOST=dev.leezr.com`, `LIVE_COCKPIT_WS_PORT=443`, `LIVE_COCKPIT_WS_SCHEME=https`, `BROADCAST_CONNECTION=reverb`. **`LIVE_COCKPIT_REALTIME` stays false.** |
| 3 | Root | Install the unit (`deploy/templates/leezr-reverb.service.example`, ENV_TAG=web3, port), `systemctl enable --now`, then check `ss -ltnp` shows 127.0.0.1 only and the log is clean. |
| 4 | Root, via ISPConfig › Sites › dev.leezr.com › Options › **Apache Directives** (never a direct edit: ISPConfig would overwrite it) | `ProxyPass /app/ ws://127.0.0.1:<port>/app/ upgrade=websocket timeout=120` + `ProxyPassReverse /app/ ws://127.0.0.1:<port>/app/`; `/apps/` (HTTP API) **not** proxied, since server-side publishing uses the loopback. Then `apachectl configtest` and a graceful reload (calm window: shared with PROD). |
| 5 | CC1 | Handshake test: `wss://dev.leezr.com/app/<KEY>?protocol=7` returns **101**. |
| 6 | Owner / root | `LIVE_COCKPIT_REALTIME=true` **last**, then `config:cache`. |
| 7 | CC1 | Replay `tests/e2e/adr96710-command-center` + `m2-*` against DEV. Check the signal arrives within a second and that polling resumes when the unit is stopped. |

## 3. Rollback (any time)
- Immediate: `LIVE_COCKPIT_REALTIME=false` + `config:cache`. Every screen goes back to 15 s polling and says so on screen.
- Then, if needed (root): stop/disable the unit, remove the ISPConfig directives, `configtest`, graceful reload.

## 4. PROD (only after DEV is qualified and with the owner's authorisation)
Same steps with a dedicated app id/key/secret and the leezr.com host, after the PROD deployment itself. **Never a prerequisite of the PROD deployment.**

## 5. Pairing-code log masking (linked prerequisite, before PROD)
The user code travels as a URL path segment (`/platform/live-cockpit/devices/pair/{code}`, `verification_uri_complete`), so it is in the Apache access logs and in any proxy or monitoring in front. The application itself logs no URL. Two options, arbitration requested:
- **(A) Server:** `SetEnvIf Request_URI "^/platform/live-cockpit/devices/pair/." pairing` + `CustomLog … env=!pairing` + a masked log for env=pairing. Needs root, ISPConfig, and the owner's authorisation; it masks only Apache, not an upstream proxy.
- **(B) Application, no infra:** the QR carries the code in the **fragment** (`…/devices/pair#ABCD-EFGH`). A fragment is never sent by the browser, so it is in no log at any layer. The page reads the fragment and immediately cleans the address (`history.replaceState`), so the URL shown stays clean (owner requirement LC-1.3: no query string). Old links (`?code=`, path segment) stay accepted. Corrective maintenance only: no redesign.
