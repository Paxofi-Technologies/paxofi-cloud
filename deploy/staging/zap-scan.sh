#!/usr/bin/env bash
# OWASP ZAP baseline scan (SRS SEC-010; Domains-first Launch Plan A9).
# Spiders the target (classic and AJAX spider, so the single-page app's own API
# calls are seen), runs ZAP's passive rules only, and fails when any alert is
# High risk. Medium and lower are reported, not blocking. It sends no attack
# payloads, so it is safe against staging.
#   deploy/staging/zap-scan.sh <base-url> [report-dir]
# The repository is public, so CI prints only alert names and counts; the full
# reports stay in the report directory on the machine that ran the scan.
# Optional, passed straight to ZAP (never printed): ZAP_AUTH_HEADER,
# ZAP_AUTH_HEADER_VALUE and ZAP_AUTH_HEADER_SITE, for the Cloudflare Access
# token on staging.
set -euo pipefail

target="${1:?usage: zap-scan.sh <base-url> [report-dir]}"
out="${2:-$PWD/zap-report}"
# ghcr.io/zaproxy/zaproxy:stable on 16 Dec 2026. Pinned by digest (deploy threat model D-03).
image="ghcr.io/zaproxy/zaproxy@sha256:d0fa70b1d435b883ed66ab97f8b50a5406dc75e9fbaeef80a8884293c8f9437c"

mkdir -p "$out"
# ZAP runs as its own non-root user inside the image and writes its reports here.
chmod 0777 "$out"

status=0
docker run --rm --network host -v "$out:/zap/wrk:rw" \
  -e ZAP_AUTH_HEADER -e ZAP_AUTH_HEADER_VALUE -e ZAP_AUTH_HEADER_SITE \
  "$image" zap-baseline.py -t "$target" -j -m 3 -I \
  -J zap.json -r zap.html -w zap.md >"$out/zap.log" 2>&1 || status=$?
# zap-baseline.py: 0 clean, 1 a rule failed, 2 warnings (ignored with -I), 3 ZAP itself failed.
if [ "$status" -ne 0 ] && [ "$status" -ne 1 ] && [ "$status" -ne 2 ]; then
  tail -n 20 "$out/zap.log" >&2 || true
  echo "::error::ZAP did not complete (exit $status)"
  exit "$status"
fi
test -s "$out/zap.json" || { echo "::error::ZAP wrote no report"; exit 1; }

# One line per alert type: risk, count, name, rule id.
jq -r '.site[].alerts[] | "\(.riskdesc)\t\(.count)\t\(.name) [\(.pluginid)]"' "$out/zap.json" | sort -r || true
high="$(jq '[.site[].alerts[] | select(.riskcode == "3")] | length' "$out/zap.json")"
medium="$(jq '[.site[].alerts[] | select(.riskcode == "2")] | length' "$out/zap.json")"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  # Names and counts only: the repository is public, so URLs and evidence stay on the runner.
  { echo "### ZAP baseline"; echo; echo "High: $high · Medium: $medium"; echo; echo '| Risk | Count | Alert |'; echo '|---|---|---|';
    jq -r '.site[].alerts[] | "| \(.riskdesc) | \(.count) | \(.name) [\(.pluginid)] |"' "$out/zap.json"; } >> "$GITHUB_STEP_SUMMARY" || true
fi
if [ "$high" -gt 0 ]; then
  echo "::error::ZAP found $high High risk alert type(s). Run deploy/staging/zap-scan.sh against a local stack for the details."
  exit 1
fi
echo "OK: ZAP baseline found no High risk alerts ($medium Medium alert type(s) reported)"
