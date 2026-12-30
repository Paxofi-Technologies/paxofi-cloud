#!/usr/bin/env bash
# Takes an encrypted off-site backup before a production release changes the
# database (deploy threat model §10 PR-12). The deploy workflow runs it between
# "Deliver backup settings" and "Release"; if it fails, nothing is released.
# Only a server that has never had a release is let through without a backup.
#   deploy/production/backup-before-release.sh <ssh config file>
set -euo pipefail

config="${1:?usage: backup-before-release.sh <ssh config file>}"
stop() { echo "::error::$*; the release was not started and nothing changed."; exit 1; }

# The agent's status ends with details that may fail on their own, so the
# answer counts, not the exit code. No clear answer means stop.
status="$(ssh -F "$config" production status)" || true
current="$(sed -n 's/^current=//p' <<<"$status")"

if [ "$current" = none ]; then
  echo "::notice::First release on this server: there is no data to back up yet."
  exit 0
fi
[[ "$current" =~ ^[0-9a-f]{40}$ ]] || stop "The server did not say which release it runs"

echo "Release $current is running. Backing up before the next one."
ssh -F "$config" production backup-now || stop "The backup before the release failed"
