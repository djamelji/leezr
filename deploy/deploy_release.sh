#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────
# deploy/deploy_release.sh — Atomic release deployment (ADR-076)
#
# Called by GitHub Actions AFTER artifact upload.
# Usage: bash deploy_release.sh <artifact.tar.gz> <app_path>
#
# The artifact is a pre-built tar.gz (no npm/composer on VPS).
# Steps: unpack → link shared → migrate → optimize → switch → cleanup
# If ANY step fails before switch, current release stays live.
# ──────────────────────────────────────────────────────────────────
set -euo pipefail

# ─── Arguments ────────────────────────────────────────────────────
ARTIFACT_PATH="${1:?Usage: deploy_release.sh <artifact.tar.gz> <app_path> [branch]}"
APP_PATH="${2:?Usage: deploy_release.sh <artifact.tar.gz> <app_path> [branch]}"
BRANCH="${3:-main}"

RELEASES_DIR="$APP_PATH/releases"
SHARED_DIR="$APP_PATH/shared"
CURRENT_LINK="$APP_PATH/current"
WEB_LINK="$APP_PATH/web"
LOG_FILE="$SHARED_DIR/storage/logs/deploy.log"

# ─── PHP binary (ISPConfig may use versioned path) ───────────────
PHP_BIN="${PHP_BIN:-php}"

# ─── Logging ──────────────────────────────────────────────────────
mkdir -p "$(dirname "$LOG_FILE")"
log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG_FILE"; }

# ─── Flock (one deploy at a time per app_path) ───────────────────
LOCK_FILE="$SHARED_DIR/.deploy.lock"
exec 200>"$LOCK_FILE"
if ! flock -n 200; then
  log "BLOCKED — another deploy is running. Exiting."
  exit 1
fi

# ─── Validate artifact ───────────────────────────────────────────
[ -f "$ARTIFACT_PATH" ] || { log "ERROR: artifact not found: $ARTIFACT_PATH"; exit 1; }

# ─── Release ID ──────────────────────────────────────────────────
TIMESTAMP="$(date +%Y%m%d%H%M%S)"
RELEASE_DIR="$RELEASES_DIR/$TIMESTAMP"

log ""
log "═══════════════════════════════════════════════════════════"
log "  DEPLOY START"
log "  Artifact : $ARTIFACT_PATH"
log "  App path : $APP_PATH"
log "═══════════════════════════════════════════════════════════"

# ─── [1/9] Create release directory ──────────────────────────────
log "→ [1/9] Create release directory"
mkdir -p "$RELEASE_DIR"

# ─── [2/9] Unpack artifact ──────────────────────────────────────
log "→ [2/9] Unpack artifact"
tar xzf "$ARTIFACT_PATH" -C "$RELEASE_DIR"

# Rename release with short SHA if metadata present
VERSION="unknown"
if [ -f "$RELEASE_DIR/.build-version" ]; then
  VERSION=$(cat "$RELEASE_DIR/.build-version")
  SHORT_SHA=$(echo "$VERSION" | head -c 7)
  NEW_DIR="$RELEASES_DIR/${TIMESTAMP}_${SHORT_SHA}"
  mv "$RELEASE_DIR" "$NEW_DIR"
  RELEASE_DIR="$NEW_DIR"
  log "  Version: $SHORT_SHA"
fi

# ─── [2.5] Remove Vite hot file if present (ADR-081) ─────────────
rm -f "$RELEASE_DIR/public/hot"

# ─── [3/9] Link shared .env + storage ───────────────────────────
log "→ [3/9] Link shared .env + storage"

# .env
ln -sfn "$SHARED_DIR/.env" "$RELEASE_DIR/.env"

# storage — remove the (empty) directory from artifact, symlink to shared
rm -rf "$RELEASE_DIR/storage"
ln -sfn "$SHARED_DIR/storage" "$RELEASE_DIR/storage"

# bootstrap/cache must exist and be writable
mkdir -p "$RELEASE_DIR/bootstrap/cache"
chmod -R ug+w "$RELEASE_DIR/bootstrap/cache"

# ─── [3.5] PREFLIGHT before ANY change outside the new release directory (security remediation gate) ───
# Steps 1-3 only wrote inside $RELEASE_DIR (unpack, links). Nothing shared with the LIVE release — shared .env,
# system packages, services, database — is touched before this check ; a refusal leaves `current` exactly as it was.
case "$BRANCH" in main|prod|production) DEPLOY_TARGET=prod ;; *) DEPLOY_TARGET=dev ;; esac
EXPECT_DB=$({ grep -E "^DB_DATABASE=" "$SHARED_DIR/.env" 2>/dev/null || true; } | head -1 | cut -d= -f2- | sed -e 's/[[:space:]]*#.*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/" -e 's/[[:space:]]*$//')
log "→ [4.8] deploy:preflight (target=$DEPLOY_TARGET, database=$EXPECT_DB) — lecture seule, ABORT si refus"
if ! ( cd "$RELEASE_DIR" && $PHP_BIN artisan deploy:preflight --target="$DEPLOY_TARGET" --expect-database="$EXPECT_DB" ) 2>&1 | tee -a "$LOG_FILE"; then
  # never leave a half-built release behind (rollback.sh without a target could pick it — trap of 2026-11-19)
  rm -rf "$RELEASE_DIR"
  log "ABORT: preflight refused — new release removed, current release and shared configuration untouched"
  exit 1
fi

# ─── [0/9] Ensure system dependencies (ADR-409) ─────────────────
log "→ [0/9] Ensure system dependencies (ImageMagick, Tesseract, Ghostscript)"
DEPS_NEEDED=""
{ command -v magick &>/dev/null || command -v convert &>/dev/null; } || DEPS_NEEDED="$DEPS_NEEDED imagemagick"
command -v tesseract &>/dev/null || DEPS_NEEDED="$DEPS_NEEDED tesseract-ocr tesseract-ocr-fra tesseract-ocr-eng"
command -v gs &>/dev/null || DEPS_NEEDED="$DEPS_NEEDED ghostscript"
command -v pdftoppm &>/dev/null || DEPS_NEEDED="$DEPS_NEEDED poppler-utils"
command -v python3 &>/dev/null || DEPS_NEEDED="$DEPS_NEEDED python3 python3-pip"
if [ -n "$DEPS_NEEDED" ]; then
  log "  Installing: $DEPS_NEEDED"
  sudo apt-get update -qq && sudo apt-get install -y -qq $DEPS_NEEDED 2>&1 | tee -a "$LOG_FILE"
else
  log "  All system deps present"
fi

# ImageMagick 6 on Ubuntu blocks PDF operations by default — allow them for document processing
for POLICY_FILE in /etc/ImageMagick-6/policy.xml /etc/ImageMagick-7/policy.xml; do
  if [ -f "$POLICY_FILE" ] && grep -q 'rights="none".*pattern="PDF"' "$POLICY_FILE"; then
    log "  Fixing ImageMagick policy for PDF support in $POLICY_FILE"
    sudo sed -i 's/<policy domain="coder" rights="none" pattern="PDF"/<policy domain="coder" rights="read|write" pattern="PDF"/' "$POLICY_FILE"
  fi
done

# ADR-414: Install Ollama for AI document analysis (if not present)
if ! command -v ollama &>/dev/null; then
  log "  Installing Ollama..."
  curl -fsSL https://ollama.com/install.sh | sh 2>&1 | tee -a "$LOG_FILE" || log "  WARNING: Ollama install failed (non-fatal)"
fi
# Ensure Ollama service is running and pull default model
if command -v ollama &>/dev/null && command -v systemctl &>/dev/null; then
  if ! systemctl is-active --quiet ollama 2>/dev/null; then
    sudo systemctl enable ollama 2>/dev/null || true
    sudo systemctl start ollama 2>/dev/null || true
    log "  Ollama service started"
    sleep 3  # wait for service to be ready
  fi
  # Pull moondream model in background (small vision model, ~1.7GB)
  if ! ollama list 2>/dev/null | grep -q "moondream"; then
    log "  Pulling moondream model (background)..."
    nohup ollama pull moondream >> "$LOG_FILE" 2>&1 &
  else
    log "  Ollama moondream model already present"
  fi
fi

# ADR-410: Install Python OpenCV dependencies in venv for document detection
PYTHON_SCRIPTS="$APP_PATH/current/scripts/python"
if [ -f "$PYTHON_SCRIPTS/requirements.txt" ]; then
  log "  Setting up Python venv for document detection"
  python3 -m venv "$PYTHON_SCRIPTS/.venv" 2>&1 | tee -a "$LOG_FILE" || true
  if [ -f "$PYTHON_SCRIPTS/.venv/bin/pip" ]; then
    "$PYTHON_SCRIPTS/.venv/bin/pip" install -q -r "$PYTHON_SCRIPTS/requirements.txt" 2>&1 | tee -a "$LOG_FILE" || log "  WARNING: pip install failed (non-fatal)"
  fi
fi

# ─── [4/9] Update build version + app version in shared .env ─────
log "→ [4/9] Update APP_BUILD_VERSION=$VERSION"
if grep -q '^APP_BUILD_VERSION=' "$SHARED_DIR/.env" 2>/dev/null; then
  sed -i "s/^APP_BUILD_VERSION=.*/APP_BUILD_VERSION=$VERSION/" "$SHARED_DIR/.env"
else
  echo "APP_BUILD_VERSION=$VERSION" >> "$SHARED_DIR/.env"
fi

# Build metadata from .app-meta (ADR-082)
if [ -f "$RELEASE_DIR/.app-meta" ]; then
  while IFS='=' read -r key value; do
    key=$(echo "$key" | xargs)
    value=$(echo "$value" | xargs)
    [ -z "$key" ] && continue
    log "  $key=$value"
    if grep -q "^${key}=" "$SHARED_DIR/.env" 2>/dev/null; then
      sed -i "s/^${key}=.*/${key}=${value}/" "$SHARED_DIR/.env"
    else
      echo "${key}=${value}" >> "$SHARED_DIR/.env"
    fi
  done < "$RELEASE_DIR/.app-meta"
else
  log "  WARN: .app-meta not found — skipping metadata injection"
fi

# Ensure AI_DRIVER is set in shared .env (default to ollama if missing)
if ! grep -q '^AI_DRIVER=' "$SHARED_DIR/.env" 2>/dev/null; then
  log "  Adding AI_DRIVER=ollama to .env"
  cat >> "$SHARED_DIR/.env" <<'AIEOF'

# AI — Ollama (ADR-414)
AI_DRIVER=ollama
OLLAMA_HOST=http://localhost:11434
OLLAMA_MODEL=moondream
OLLAMA_VISION_MODEL=moondream
OLLAMA_TIMEOUT=120
AIEOF
fi

# ─── [5/9] Base de données — séparation d'environnement (sécurité) ──
# PRODUCTION (main) : JAMAIS de reset destructif. Migrations additives + seeder
# de référence idempotent uniquement. Protège les données clients réelles.
# DEV (web3) : base réinitialisable + données de démo (pas de clients réels).
# ─── DEV security gate (doc 43) — preflight + verified backup, BOTH branches ─────────────────
# deploy:preflight (read only) refuses an undeclared / unexpected environment, APP_ENV local|testing, APP_DEBUG on,
# retired seeding flags, a public admin password, the simulated antivirus, and any account still accepting a public
# password. It runs BEFORE the backup and the migrations : a refusal leaves the database and `current` untouched.
verified_backup() {
  # ─── [4.9] Sauvegarde DB VÉRIFIÉE avant migration (PROD uniquement) — ADR-737 ───
  # Échec backup ⇒ abort AVANT migrate : base PROD intacte, `current` reste live.
  log "→ [4.9] Backup DB vérifié (avant migrations)"
  set -o pipefail
  # security gate : a missing key yields an empty value (handled by the explicit checks below), never a silent exit
  _envval() { { grep -E "^$1=" "$SHARED_DIR/.env" 2>/dev/null || true; } | head -1 | cut -d= -f2- | sed -e 's/[[:space:]]*#.*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/" -e 's/[[:space:]]*$//'; }
  DB_H=$(_envval DB_HOST); DB_P=$(_envval DB_PORT); DB_N=$(_envval DB_DATABASE); DB_U=$(_envval DB_USERNAME); DB_W=$(_envval DB_PASSWORD)
  if [ -z "$DB_N" ] || [ -z "$DB_U" ]; then log "ERROR: credentials DB introuvables dans .env — ABORT avant migrate"; exit 1; fi
  BK_DIR="$SHARED_DIR/backups"; mkdir -p "$BK_DIR"; chmod 700 "$BK_DIR"   # hors webroot
  MYCNF="$(mktemp "${TMPDIR:-/tmp}/leezr-my.XXXXXX")"; chmod 600 "$MYCNF"
  trap 'rm -f "$MYCNF" 2>/dev/null || true' EXIT                          # pas de creds résiduels
  printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "$DB_H" "${DB_P:-3306}" "$DB_U" "$DB_W" > "$MYCNF"
  BK_FILE="$BK_DIR/pre-deploy_${TIMESTAMP}_${SHORT_SHA}.sql.gz"
  if ! mysqldump --defaults-extra-file="$MYCNF" --single-transaction --quick --routines --no-tablespaces "$DB_N" | gzip -c > "$BK_FILE"; then
    log "ERROR: mysqldump a échoué — ABORT avant toute migration (base intacte)"; exit 1
  fi
  chmod 600 "$BK_FILE"
  gzip -t "$BK_FILE" || { log "ERROR: backup gzip corrompu — ABORT"; exit 1; }
  # Preuve de structure SQL EXPLOITABLE (pas un simple gzip non vide), SANS early-close de pipe
  # (grep -c lit tout le flux → pas de SIGPIPE/pipefail parasite) : ≥1 CREATE TABLE ET marqueur de fin.
  CT_COUNT=$(gzip -dc "$BK_FILE" 2>/dev/null | grep -c 'CREATE TABLE' || true)
  if [ "${CT_COUNT:-0}" -lt 1 ]; then
    log "ERROR: backup sans structure SQL attendue (0 CREATE TABLE) — ABORT"; exit 1
  fi
  if ! gzip -dc "$BK_FILE" 2>/dev/null | tail -3 | grep -q 'Dump completed'; then
    log "ERROR: backup incomplet (marqueur mysqldump 'Dump completed' absent) — ABORT"; exit 1
  fi
  log "  Structure vérifiée: $CT_COUNT tables + dump complet"
  log "  Backup vérifié: $(basename "$BK_FILE") ($(du -h "$BK_FILE" | cut -f1)) — rétention 10 (hors webroot, chmod 600)"
  ls -1t "$BK_DIR"/pre-deploy_*.sql.gz 2>/dev/null | tail -n +11 | xargs -r rm -f
}

cd "$RELEASE_DIR"
if [ "$BRANCH" = "main" ] || [ "$BRANCH" = "prod" ] || [ "$BRANCH" = "production" ]; then
  verified_backup   # [4.9] backup verified before migrations (shared with DEV since the security gate)

  # ─── [4.95] Pré-check UNIQUE workforce_timesheet_periods — abort si doublons (ADR-699/737) ───
  log "→ [4.95] Pré-check doublons (company_id, employee_id, period_start, period_end)"
  TBL_EXISTS=$(mysql --defaults-extra-file="$MYCNF" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_N' AND table_name='workforce_timesheet_periods';" 2>/dev/null || echo 0)
  if [ "${TBL_EXISTS:-0}" -ge 1 ]; then
    DUP=$(mysql --defaults-extra-file="$MYCNF" -N -B "$DB_N" -e "SELECT COUNT(*) FROM (SELECT 1 FROM workforce_timesheet_periods GROUP BY company_id,employee_id,period_start,period_end HAVING COUNT(*)>1) d;" 2>/dev/null || echo ERR)
    if [ "$DUP" = "ERR" ]; then log "ERROR: pré-check doublons a échoué (requête) — ABORT par prudence"; exit 1; fi
    if [ "${DUP:-0}" -gt 0 ]; then
      log "ARRÊT: $DUP groupe(s) en doublon sur workforce_timesheet_periods — la contrainte UNIQUE échouerait (aucune migration lancée)."
      log "Tuples concernés (identifiants + bornes, sans donnée personnelle) :"
      mysql --defaults-extra-file="$MYCNF" "$DB_N" -e "SELECT company_id,employee_id,period_start,period_end,COUNT(*) AS n FROM workforce_timesheet_periods GROUP BY company_id,employee_id,period_start,period_end HAVING n>1 LIMIT 50;" 2>&1 | tee -a "$LOG_FILE"
      log "→ Dédupliquer MANUELLEMENT avant redéploiement (aucune suppression/fusion automatique)."
      exit 1
    fi
  fi
  log "  Pré-check OK (0 doublon) — migrations additives sûres"

  log "→ [5/9] migrate --force (production — aucun reset destructif)"
  $PHP_BIN artisan migrate --force 2>&1 | tee -a "$LOG_FILE"
  # ADR-832 : synchronisation des définitions système — installe les nouveautés, n'écrase plus aucune
  # configuration administrée dans Platform (conflits signalés dans le journal et le rapport JSON).
  log "→ [5.5] system:sync (définitions système ; configurations Platform préservées — ADR-832)"
  $PHP_BIN artisan system:sync --force --json="$SHARED_DIR/storage/logs/system-sync-$TIMESTAMP.json" 2>&1 | tee -a "$LOG_FILE"
  # ADR-896 — prerequisite : every declared notification topic is installed (else notifications are silently lost).
  log "→ [5.5b] notifications:check-topics (lecture seule — ABORT si un sujet déclaré manque en base)"
  $PHP_BIN artisan notifications:check-topics 2>&1 | tee -a "$LOG_FILE"
else
  # DEV (web3) : déploiement NON destructif par défaut (ADR-654). `migrate --force` est additif ;
  # le seeding est idempotent (bootstrap) sur une base existante → collaborateurs, contrats,
  # documents, demandes et preuves de recette PRÉSERVÉS entre déploiements. Population initiale
  # complète uniquement si la base est vide. Le reset destructif n'est JAMAIS fait au déploiement :
  # il passe par la commande explicite `php artisan leezr:dev-reset --force --i-have-a-backup`.
  verified_backup   # DEV security gate : the DEV database is backed up and verified before any migration too
  log "→ [5/9] migrate --force (DEV additif — préserve les données de recette)"
  $PHP_BIN artisan migrate --force 2>&1 | tee -a "$LOG_FILE"
  log "→ [5.5] leezr:dev-bootstrap (non destructif : population initiale si vide, sinon bootstrap idempotent)"
  $PHP_BIN artisan leezr:dev-bootstrap 2>&1 | tee -a "$LOG_FILE"
  # ADR-832 : le DEV reçoit enfin les nouvelles définitions (modules, permissions, thèmes) à chaque déploiement,
  # sans écraser ce qui a été réglé dans Platform (prouvé sur clones : docs/bmad/LEEZR-4-0-SYSTEMSEEDER-FINAL.md).
  log "→ [5.6] system:sync (définitions système ; configurations Platform préservées — ADR-832)"
  $PHP_BIN artisan system:sync --force --json="$SHARED_DIR/storage/logs/system-sync-$TIMESTAMP.json" 2>&1 | tee -a "$LOG_FILE"
  # ADR-896 — prerequisite : every declared notification topic is installed (else notifications are silently lost).
  log "→ [5.6b] notifications:check-topics (lecture seule — ABORT si un sujet déclaré manque en base)"
  $PHP_BIN artisan notifications:check-topics 2>&1 | tee -a "$LOG_FILE"
fi

# ADR-422: Fix permissions on seeded document files (created as root, needs to be readable by web user)
# Laravel 12 local disk = storage/app/private/ (not storage/app/)
SEED_DIR="$SHARED_DIR/storage/app/private/documents/seed"
if [ -d "$SEED_DIR" ]; then
  chmod -R 755 "$SEED_DIR" 2>/dev/null || true
  VHOST_SEED_OWNER=$(stat -c '%U:%G' "$RELEASES_DIR" 2>/dev/null || echo "")
  if [ -n "$VHOST_SEED_OWNER" ] && [ "$VHOST_SEED_OWNER" != "root:root" ]; then
    chown -R "$VHOST_SEED_OWNER" "$SEED_DIR" 2>/dev/null || true
  fi
  log "  Fixed seed document permissions"
fi

# ADR-973 — worker units are PREPARED here (in /tmp) and INSTALLED only after the symlink switch : a unit whose command
# needs the new code (e.g. `queue:work database-long`) must never be (re)started by systemd against the old release —
# neither during the deploy (Restart=always, --max-time) nor after an abort before the switch.
QUEUE_UNITS=()

# ─── [6/9] Setup AI queue worker (systemd) — ADR-416 / ADR-738 ───
# P0 ISOLATION (ADR-738): systemd units are namespaced PER ENVIRONMENT
# (web2=prod, web3=dev) so a deploy to one env NEVER clobbers the
# other's workers/scheduler. Previously the units were shared
# (leezr-queue-ai / leezr-queue-default) → the last deploy won and
# PROD ended up with no worker. Each env now owns -web2 / -web3 units.
log "→ [6/9] Setup AI queue worker (systemd)"
ENV_TAG=$(basename "$APP_PATH")          # web2 (prod) | web3 (dev)
QUEUE_SERVICE="leezr-queue-ai-${ENV_TAG}"
VHOST_USER=$(stat -c '%U' "$RELEASES_DIR" 2>/dev/null || echo "www-data")
VHOST_GROUP=$(stat -c '%G' "$RELEASES_DIR" 2>/dev/null || echo "www-data")

# One-time migration: remove legacy NON-namespaced units that let web2
# and web3 overwrite each other (the P0 isolation defect). Done
# UNCONDITIONALLY (stop/disable/rm/reset-failed) so it also catches a
# loaded-but-fileless unit that a grep on list-unit-files would miss.
for legacy in leezr-queue-ai leezr-queue-default; do
  EXISTED=""
  systemctl cat "${legacy}.service" &>/dev/null && EXISTED=1
  sudo systemctl stop "$legacy" 2>/dev/null || true
  sudo systemctl disable "$legacy" 2>/dev/null || true
  sudo rm -f "/etc/systemd/system/${legacy}.service" 2>/dev/null || true
  sudo systemctl reset-failed "$legacy" 2>/dev/null || true
  [ -n "$EXISTED" ] && log "  Removed legacy shared unit: ${legacy}.service"
done
sudo systemctl daemon-reload 2>/dev/null || true

cat > /tmp/${QUEUE_SERVICE}.service <<QEOF
[Unit]
Description=Leezr AI + long Queue Worker ($ENV_TAG / $BRANCH) — ADR-973 profile database-long
After=network.target

[Service]
User=$VHOST_USER
Group=$VHOST_GROUP
WorkingDirectory=$CURRENT_LINK
ExecStart=$PHP_BIN $CURRENT_LINK/artisan queue:work database-long --queue=ai,long --sleep=3 --tries=3 --timeout=300 --max-jobs=100 --max-time=3600
# ADR-973 — graceful stop : SIGTERM lets the running job finish (≤ 300 s) before systemd kills it.
TimeoutStopSec=330
Restart=always
RestartSec=5
StandardOutput=append:$SHARED_DIR/storage/logs/queue-ai.log
StandardError=append:$SHARED_DIR/storage/logs/queue-ai.log

[Install]
WantedBy=multi-user.target
QEOF

QUEUE_UNITS+=("$QUEUE_SERVICE") # ADR-973 : installed AFTER the switch (see [9.5/9])
log "  Queue worker service prepared ($QUEUE_SERVICE)"

# ─── [6.5/9] Setup default queue worker (systemd) — ADR-431b/738 ─
log "→ [6.5/9] Setup default queue worker (systemd)"
QUEUE_DEFAULT_SERVICE="leezr-queue-default-${ENV_TAG}"

cat > /tmp/${QUEUE_DEFAULT_SERVICE}.service <<QDEOF
[Unit]
Description=Leezr Default Queue Worker ($ENV_TAG / $BRANCH)
After=network.target

[Service]
User=$VHOST_USER
Group=$VHOST_GROUP
WorkingDirectory=$CURRENT_LINK
ExecStart=$PHP_BIN $CURRENT_LINK/artisan queue:work --queue=default --sleep=3 --tries=3 --timeout=60 --max-jobs=100 --max-time=3600
TimeoutStopSec=90
Restart=always
RestartSec=5
StandardOutput=append:$SHARED_DIR/storage/logs/queue-default.log
StandardError=append:$SHARED_DIR/storage/logs/queue-default.log

[Install]
WantedBy=multi-user.target
QDEOF

QUEUE_UNITS+=("$QUEUE_DEFAULT_SERVICE") # ADR-973 : installed AFTER the switch (see [9.5/9])
log "  Default queue worker service prepared ($QUEUE_DEFAULT_SERVICE)"

# ─── [6.6/9] Setup exports queue worker (systemd) — ADR-973 ─────
# Company data extraction (up to 30 min) on its own connection (`database-exports`, retry_after 2100 > 1800 + margin)
# and its own worker : one extraction at a time, never in the way of billing, mails, AI or the cockpit. Graceful stop
# lets a running extraction finish ; tries 1 — an interrupted extraction is failed and cleaned, never re-run blindly.
log "→ [6.6/9] Setup exports queue worker (systemd)"
QUEUE_EXPORTS_SERVICE="leezr-queue-exports-${ENV_TAG}"

cat > /tmp/${QUEUE_EXPORTS_SERVICE}.service <<QXEOF
[Unit]
Description=Leezr Exports Queue Worker ($ENV_TAG / $BRANCH) — ADR-973 profile database-exports
After=network.target

[Service]
User=$VHOST_USER
Group=$VHOST_GROUP
WorkingDirectory=$CURRENT_LINK
ExecStart=$PHP_BIN $CURRENT_LINK/artisan queue:work database-exports --queue=exports --sleep=5 --tries=1 --timeout=1800 --max-jobs=20 --max-time=7200 --memory=1024
TimeoutStopSec=1830
Restart=always
RestartSec=5
StandardOutput=append:$SHARED_DIR/storage/logs/queue-exports.log
StandardError=append:$SHARED_DIR/storage/logs/queue-exports.log

[Install]
WantedBy=multi-user.target
QXEOF

QUEUE_UNITS+=("$QUEUE_EXPORTS_SERVICE") # ADR-973 : installed AFTER the switch (see [9.5/9])
log "  Exports queue worker service prepared ($QUEUE_EXPORTS_SERVICE)"

# ─── [6.7/9] Remove redundant systemd scheduler — ADR-739 ───────
# schedule:run is driven by the per-site ISPConfig cron (one per env,
# runs as the web user). The systemd scheduler timer added in ADR-738
# DUPLICATED it (two schedule:run/min → double-run risk on billing).
# Remove it idempotently; the namespaced WORKERS above are kept.
# ISPConfig cron remains the SINGLE scheduler source per env.
log "→ [6.7/9] Remove redundant systemd scheduler (ISPConfig cron = single source)"
for sched in "leezr-scheduler-${ENV_TAG}.timer" "leezr-scheduler-${ENV_TAG}.service"; do
  if systemctl cat "$sched" &>/dev/null; then
    sudo systemctl stop "$sched" 2>/dev/null || true
    sudo systemctl disable "$sched" 2>/dev/null || true
    sudo rm -f "/etc/systemd/system/${sched}" 2>/dev/null || true
    sudo systemctl reset-failed "$sched" 2>/dev/null || true
    log "  Removed redundant scheduler unit: ${sched}"
  fi
done
sudo systemctl daemon-reload 2>/dev/null || true

# ─── [7/9] Clear + optimize ─────────────────────────────────────
log "→ [7/9] Clear caches + optimize"
$PHP_BIN artisan config:clear 2>&1 | tee -a "$LOG_FILE"
$PHP_BIN artisan route:clear  2>&1 | tee -a "$LOG_FILE"
$PHP_BIN artisan view:clear   2>&1 | tee -a "$LOG_FILE"
$PHP_BIN artisan optimize     2>&1 | tee -a "$LOG_FILE"

# Fix bootstrap/cache permissions — optimize creates files as deploy user
# but PHP-FPM runs as ISPConfig web user (e.g. web3:client1)
# Detect web user from releases/ dir (owned by ISPConfig web user)
VHOST_OWNER=$(stat -c '%U:%G' "$RELEASES_DIR" 2>/dev/null || echo "")
if [ -n "$VHOST_OWNER" ] && [ "$VHOST_OWNER" != "root:root" ]; then
  sudo chown -R "$VHOST_OWNER" "$RELEASE_DIR/bootstrap/cache" 2>/dev/null || true
  log "  bootstrap/cache ownership → $VHOST_OWNER"
fi
# Least privilege (Lot 6 follow-up) : the PHP pool, the scheduler (ISPConfig cron) and the workers all run as the vhost
# user, the owner — nobody else writes here. Was a+rw : config.php / routes are PHP files executed by the site.
sudo chmod -R u=rwX,go=rX "$RELEASE_DIR/bootstrap/cache" 2>/dev/null || true

# ─── [7.5] Storage — NO symlink (ADR-401) ──────────────────────────
log "→ [7.5] Storage (PHP route, no symlink)"
# ISPConfig uses SymLinksIfOwnerMatch which blocks Apache from following
# the public/storage symlink (403). StorageFileController serves files
# via PHP instead, bypassing the symlink entirely.
# We MUST remove any existing symlink so Apache falls through to the
# .htaccess rewrite → index.php → Laravel → StorageFileController.
mkdir -p "$SHARED_DIR/storage/app/public"
rm -f "$RELEASE_DIR/public/storage"
log "  public/storage symlink removed — files served via PHP route"

# ─── [7.6] Shared storage ownership — durable (ADR-963 closure, PROD P1) ───
# The deploy runs as root and so does every artisan call above : the files and directories they CREATE in the shared
# storage (compiled views, logs, sync reports — and, once, storage/app/private itself, 700 as Laravel creates private
# directories) end up root-owned, unreadable or unwritable by the PHP pool and the workers (web user). Only entries
# owned by root are handed back to the vhost owner : no blanket recursive chown, modes untouched (the private disk stays
# 700, owner-only), never 777. Then the web user must read AND write the private disk, the logs and the compiled views,
# otherwise the deploy stops BEFORE the switch (the live release keeps running).
log "→ [7.6] Shared storage ownership"
if [ -n "$VHOST_OWNER" ] && [ "$VHOST_OWNER" != "root:root" ]; then
  FIXED=$(sudo find "$SHARED_DIR/storage" \( -user root -o -group root \) -print 2>/dev/null | wc -l | tr -d ' ')
  sudo find "$SHARED_DIR/storage" \( -user root -o -group root \) -exec chown -h "$VHOST_OWNER" {} + 2>/dev/null || true
  log "  root-owned entries handed back to $VHOST_OWNER: $FIXED"
  mkdir -p "$SHARED_DIR/storage/app/private" && sudo chown "$VHOST_OWNER" "$SHARED_DIR/storage/app/private"
  for d in "$SHARED_DIR/storage/app/private" "$SHARED_DIR/storage/logs" "$SHARED_DIR/storage/framework/views" "$RELEASE_DIR/bootstrap/cache"; do
    if ! sudo -u "$VHOST_USER" test -r "$d" -a -w "$d" -a -x "$d"; then
      log "ABORT: $VHOST_USER cannot read/write $d — current release untouched"
      exit 1
    fi
  done
  log "  $VHOST_USER reads and writes the private disk, the logs, the compiled views and bootstrap/cache"
fi

# ─── [8/9] Health check (BEFORE switch) ─────────────────────────
log "→ [8/9] Health check"
$PHP_BIN artisan route:list    > /dev/null
$PHP_BIN artisan migrate:status > /dev/null
# ADR-973 — no job left on a queue the new topology no longer routes it to (e.g. an old export on `default`), no job on an
# undeclared queue : the switch waits until they are drained (nothing is purged, no payload rewritten). See deployment §10.
if ! $PHP_BIN artisan queue:topology --pre-deploy 2>&1 | tee -a "$LOG_FILE"; then
  log "ABORT: queue topology pre-deploy check failed — current release and worker units untouched"
  exit 1
fi
log "  Health check passed"

# ─── [9/9] Atomic symlink switch ────────────────────────────────
log "→ [9/9] Switch symlinks"

# ISPConfig sets immutable flag (chattr +i) on the web root via cron.
# Remove it before symlink operations, re-set after.
sudo chattr -i "$APP_PATH" 2>/dev/null || true

# current → release (atomic via mv -Tf = single rename() syscall)
ln -sfn "$RELEASE_DIR" "${CURRENT_LINK}.tmp"
mv -Tf "${CURRENT_LINK}.tmp" "$CURRENT_LINK"
log "  current → $(basename "$RELEASE_DIR")"

# web → current/public (Apache/Nginx document root)
ln -sfn "$CURRENT_LINK/public" "${WEB_LINK}.tmp"
mv -Tf "${WEB_LINK}.tmp" "$WEB_LINK"
log "  web → current/public"

# Re-set immutable flag (ISPConfig cron will do it anyway)
sudo chattr +i "$APP_PATH" 2>/dev/null || true

# Reload PHP-FPM (clear OPcache + realpath cache)
# Detect PHP version from the binary used by the app, then reload matching FPM
if command -v systemctl &> /dev/null; then
  APP_PHP_VER=$($PHP_BIN -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null)
  if [ -n "$APP_PHP_VER" ]; then
    FPM_SERVICE="php${APP_PHP_VER}-fpm"
    sudo systemctl reload "$FPM_SERVICE" 2>/dev/null \
      && log "  PHP-FPM reloaded ($FPM_SERVICE)" \
      || log "  WARN: PHP-FPM reload failed for $FPM_SERVICE"
  else
    log "  WARN: Could not detect PHP version from $PHP_BIN"
  fi
fi

# ─── [9.5/9] Install queue worker units (ADR-973 : only now that current is the new release) ───
for unit in "${QUEUE_UNITS[@]}"; do
  sudo cp "/tmp/${unit}.service" "/etc/systemd/system/${unit}.service"
done
sudo systemctl daemon-reload
for unit in "${QUEUE_UNITS[@]}"; do
  sudo systemctl enable "$unit" 2>/dev/null || true
  log "  queue worker unit installed ($unit)"
done

# ADR-973 — between the pre-deploy check [8/9] and the switch, the OLD web code may still have dispatched a job on its old
# queue (seconds). Reported (never purged) so the operator sees it ; the default worker drains it as before.
$PHP_BIN artisan queue:topology --pre-deploy > /dev/null 2>&1 || log "  WARN: a job dispatched by the previous release during the switch waits on its old queue — see deployment §10 (drained by the default worker)"

# Restart queue workers to pick up new code (ADR-416, ADR-431b)
if sudo systemctl is-enabled "$QUEUE_SERVICE" &>/dev/null 2>&1; then
  # ADR-973 — --no-block : the graceful stop (≤ 330 s, running job finishes) must not stall the deploy
  sudo systemctl restart --no-block "$QUEUE_SERVICE" 2>/dev/null \
    && log "  AI + long queue worker restart requested ($QUEUE_SERVICE)" \
    || log "  WARN: AI queue worker restart failed"
fi
if sudo systemctl is-enabled "$QUEUE_DEFAULT_SERVICE" &>/dev/null 2>&1; then
  sudo systemctl restart "$QUEUE_DEFAULT_SERVICE" 2>/dev/null \
    && log "  Default queue worker restarted ($QUEUE_DEFAULT_SERVICE)" \
    || log "  WARN: Default queue worker restart failed"
fi
# ADR-973 — the exports worker finishes a running extraction (≤ 30 min) before restarting : never block the deploy on it
QUEUE_EXPORTS_SERVICE="leezr-queue-exports-${ENV_TAG}"
if sudo systemctl is-enabled "$QUEUE_EXPORTS_SERVICE" &>/dev/null 2>&1; then
  sudo systemctl restart --no-block "$QUEUE_EXPORTS_SERVICE" 2>/dev/null \
    && log "  Exports queue worker restart requested ($QUEUE_EXPORTS_SERVICE)" \
    || log "  WARN: Exports queue worker restart failed"
fi

# ─── Cleanup old releases (keep 5) ──────────────────────────────
log "  Cleaning old releases (keeping 5)..."
cd "$RELEASES_DIR"
ls -1dt */ 2>/dev/null | tail -n +6 | while read -r OLD; do
  log "    Removing: $OLD"
  rm -rf "$OLD"
done

# Cleanup artifact from /tmp
rm -f "$ARTIFACT_PATH"

# ─── Done ────────────────────────────────────────────────────────
DURATION=$SECONDS
log ""
log "═══════════════════════════════════════════════════════════"
log "  DEPLOY OK: $(date '+%Y-%m-%d %H:%M:%S')"
log "  Version  : $VERSION"
log "  Release  : $(basename "$RELEASE_DIR")"
log "  Duration : ${DURATION}s"
log "═══════════════════════════════════════════════════════════"
log ""
