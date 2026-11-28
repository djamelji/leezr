#!/usr/bin/env bash
# ADR-932 — LOCAL recurring convention watch on macOS : one launchd agent (never the global Laravel scheduler) running
# scripts/conventions-watch.sh every N seconds (default 6 h) on the official KALI archive. Requires, in .env :
# CONVENTIONS_SYNC_ENABLED=true, CONVENTIONS_WATCH_ENABLED=true, CONVENTIONS_KALI_ARCHIVE=<…/kali/global>.
# Uninstall : launchctl bootout gui/$(id -u)/com.leezr.conventions-watch && rm ~/Library/LaunchAgents/com.leezr.conventions-watch.plist
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
EVERY="${1:-21600}"
LABEL=com.leezr.conventions-watch
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
PHP_DIR="$(dirname "$(command -v php)")"
mkdir -p "$HOME/Library/LaunchAgents" "$ROOT/storage/logs"
cat > "$PLIST" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key><array><string>/bin/bash</string><string>$ROOT/scripts/conventions-watch.sh</string><string>kali_archive</string></array>
  <key>EnvironmentVariables</key><dict>
    <key>PATH</key><string>$PHP_DIR:/usr/bin:/bin:/usr/sbin:/sbin</string>
    <key>CONVENTIONS_WATCH_EVERY</key><string>$EVERY</string>
    <key>CONVENTIONS_WATCH_RUNNER</key><string>launchd</string>
  </dict>
  <key>StartInterval</key><integer>$EVERY</integer>
  <key>RunAtLoad</key><true/>
  <key>StandardOutPath</key><string>$ROOT/storage/logs/conventions-watch.log</string>
  <key>StandardErrorPath</key><string>$ROOT/storage/logs/conventions-watch.log</string>
</dict></plist>
PL
launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$PLIST"
echo "installed $LABEL every ${EVERY}s"
