#!/usr/bin/env bash
# Proves backup-before-release.sh with a stand-in for ssh: a running server is
# backed up, an empty one is let through, and anything unclear stops.
# It also checks that the deploy workflow runs it before the release.
#   deploy/production/test-backup-before-release.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

cat > "$work/ssh" <<'STUB'
#!/usr/bin/env bash
[ "$1 $3" = "-F production" ] || exit 99
echo "$4" >> "$CALLS"
case "$4" in
  status) printf '%b' "$STATUS"; exit "$STATUS_EXIT" ;;
  backup-now) exit "$BACKUP_EXIT" ;;
  *) exit 99 ;;
esac
STUB
chmod +x "$work/ssh"

# try <status text> <status exit> <backup exit> <expected exit> <expected calls>
try() {
  local rc=0
  : > "$work/calls"
  PATH="$work:$PATH" CALLS="$work/calls" STATUS="$1" STATUS_EXIT="$2" BACKUP_EXIT="$3" \
    "$here/backup-before-release.sh" "$work/config" >"$work/out" 2>&1 || rc=$?
  [ "$rc" = "$4" ] || fail "exit $rc instead of $4 for status '$1': $(cat "$work/out")"
  [ "$(paste -sd ' ' "$work/calls")" = "$5" ] || fail "called '$(paste -sd ' ' "$work/calls")' instead of '$5' for status '$1'"
}

sha="$(printf 'a%.0s' {1..40})"
try "environment=production\ncurrent=$sha\nprevious=none\n" 0 0 0 "status backup-now"
try "environment=production\ncurrent=$sha\nprevious=none\n" 1 0 0 "status backup-now"
try "environment=production\ncurrent=$sha\nprevious=none\n" 0 1 1 "status backup-now"
grep -q 'the release was not started' "$work/out" || fail "a failed backup does not say that nothing was released"
try "environment=production\ncurrent=none\nprevious=none\n" 0 0 0 "status"
try "" 255 0 1 "status"
try "environment=production\ncurrent=\nprevious=none\n" 0 0 1 "status"
try "environment=production\ncurrent=${sha}0\nprevious=none\n" 0 0 1 "status"
try "current=none\ncurrent=$sha\n" 0 0 1 "status"

python3 - "$here/../../.github/workflows/deploy-production.yml" <<'PY'
import sys, yaml
steps = yaml.safe_load(open(sys.argv[1]))["jobs"]["deploy"]["steps"]
runs = [step.get("run", "") for step in steps]
backup = [i for i, run in enumerate(runs) if "deploy/production/backup-before-release.sh" in run]
settings = [i for i, run in enumerate(runs) if run.rstrip().endswith("production backup-config")]
release = [i for i, run in enumerate(runs) if 'production release "$GITHUB_SHA"' in run]
assert len(backup) == len(settings) == len(release) == 1, (backup, settings, release)
assert settings[0] < backup[0] and backup[0] + 1 == release[0], "the backup is not the step right before the release"
step = steps[backup[0]]
assert step["if"] == "inputs.action == 'deploy'" and "continue-on-error" not in step, step
PY
echo "OK: a release waits for a backup, an empty server needs none, and anything unclear stops"
