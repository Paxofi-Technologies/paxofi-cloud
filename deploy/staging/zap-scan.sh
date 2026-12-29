#!/usr/bin/env bash
# OWASP ZAP baseline scan (SRS SEC-010; Domains-first Launch Plan A9).
# Spiders the target (classic and AJAX spider, so the single-page app's own API
# calls are seen), runs ZAP's passive rules only, and fails when any alert is
# High risk on the target's own host. Medium and lower, and alerts on other
# hosts the pages load (such as Cloudflare's Turnstile challenge), are
# reported, not blocking: we cannot change those pages. It sends no attack
# payloads, so it is safe against staging.
#   deploy/staging/zap-scan.sh <base-url> [report-dir]
# The repository is public, so CI prints alert names and counts, plus the page
# (site and path only) of each High risk alert so it can be found; the full
# reports stay in the report directory on the machine that ran the scan.
# Cloudflare Access (staging): set CF_ACCESS_ORIGIN (scheme://host, the
# target's origin), CF_ACCESS_CLIENT_ID and CF_ACCESS_CLIENT_SECRET. The ZAP
# hook in zap-hooks.py then sends the service-token headers on every request to
# that origin only, and the scan stops unless Access admits ZAP. The values pass
# into the container by name only and are never printed.
set -euo pipefail

target="${1:?usage: zap-scan.sh <base-url> [report-dir]}"
out="${2:-$PWD/zap-report}"
# ghcr.io/zaproxy/zaproxy:stable on 16 Dec 2026. Pinned by digest (deploy threat model D-03).
image="ghcr.io/zaproxy/zaproxy@sha256:d0fa70b1d435b883ed66ab97f8b50a5406dc75e9fbaeef80a8884293c8f9437c"

here="$(cd "$(dirname "$0")" && pwd)"

mkdir -p "$out"
# ZAP runs as its own non-root user inside the image and writes its reports here.
chmod 0777 "$out"
rm -f "$out/zap.json" "$out/cf-access-admitted"

access=()
if [ -n "${CF_ACCESS_ORIGIN:-}" ]; then
  if [ -z "${CF_ACCESS_CLIENT_ID:-}" ] || [ -z "${CF_ACCESS_CLIENT_SECRET:-}" ]; then
    echo "::error::CF_ACCESS_ORIGIN is set but CF_ACCESS_CLIENT_ID or CF_ACCESS_CLIENT_SECRET is not"
    exit 1
  fi
  case "$target" in
    "$CF_ACCESS_ORIGIN"/*) ;;
    *) echo "::error::The target is not on CF_ACCESS_ORIGIN"; exit 1 ;;
  esac
  # zap-baseline.py silently skips a hook file it cannot find, so check here.
  test -r "$here/zap-hooks.py" || { echo "::error::zap-hooks.py is missing"; exit 1; }
  access=(-v "$here/zap-hooks.py:/zap/hooks/cf_access.py:ro"
          -e CF_ACCESS_ORIGIN -e CF_ACCESS_CLIENT_ID -e CF_ACCESS_CLIENT_SECRET)
fi

status=0
docker run --rm --network host -v "$out:/zap/wrk:rw" "${access[@]}" \
  "$image" zap-baseline.py -t "$target" -j -m 3 -I \
  ${access[@]:+--hook=/zap/hooks/cf_access.py} \
  -J zap.json -r zap.html -w zap.md >"$out/zap.log" 2>&1 || status=$?
# zap-baseline.py: 0 clean, 1 a rule failed, 2 warnings (ignored with -I), 3 ZAP itself failed.
if [ "$status" -ne 0 ] && [ "$status" -ne 1 ] && [ "$status" -ne 2 ]; then
  tail -n 20 "$out/zap.log" >&2 || true
  echo "::error::ZAP did not complete (exit $status)"
  exit "$status"
fi
test -s "$out/zap.json" || { echo "::error::ZAP wrote no report"; exit 1; }
# Belt and braces: without the hook's marker the scan may have seen only
# Access's error pages, which would pass without testing the application.
if [ -n "${CF_ACCESS_ORIGIN:-}" ] && [ ! -s "$out/cf-access-admitted" ]; then
  echo "::error::ZAP ran without confirming that Cloudflare Access admitted it"
  exit 1
fi

# The target's own host: only its alerts can fail the scan.
own_host="$(printf '%s' "$target" | sed -E 's#^[A-Za-z][A-Za-z0-9+.-]*://([^/@]*@)?([^/:]+).*$#\2#' | tr 'A-Z' 'a-z')"
# One line per alert type: risk, count, whose page, name, rule id. An alert on
# another host is named with that host, so nobody takes it for ours.
own_or_other='def where(h): if (."@host" | ascii_downcase) == h then "our site" else (."@host" // "unknown host") end;'
jq -r --arg h "$own_host" "$own_or_other"' .site[] | where($h) as $w | .alerts[] | "\(.riskdesc)\t\(.count)\t\($w)\t\(.name) [\(.pluginid)]"' "$out/zap.json" | sort -r || true
high="$(jq --arg h "$own_host" '[.site[] | select((."@host" | ascii_downcase) == $h) | .alerts[] | select(.riskcode == "3")] | length' "$out/zap.json")"
other_high="$(jq --arg h "$own_host" '[.site[] | select((."@host" | ascii_downcase) != $h) | .alerts[] | select(.riskcode == "3")] | length' "$out/zap.json")"
# Where each High risk alert was seen: scheme, host and path only. Query
# strings, fragments and any user info are cut, and the evidence (the matched
# text itself) never leaves the runner.
high_pages="$(jq -r '.site[].alerts[] | select(.riskcode == "3") | . as $a | .instances[]?
    | "\($a.name) [\($a.pluginid)]: \(.method // "GET") \(.uri | sub("[?#].*$"; "") | sub("^(?<s>[A-Za-z][A-Za-z0-9+.-]*://)[^/@]*@"; "\(.s)"))"' \
  "$out/zap.json" | sort -u | head -n 20 || true)"
if [ -n "$high_pages" ]; then
  echo "High risk alert pages:"
  printf '%s\n' "$high_pages" | sed 's/^/  /'
fi
medium="$(jq --arg h "$own_host" '[.site[] | select((."@host" | ascii_downcase) == $h) | .alerts[] | select(.riskcode == "2")] | length' "$out/zap.json")"
other_medium="$(jq --arg h "$own_host" '[.site[] | select((."@host" | ascii_downcase) != $h) | .alerts[] | select(.riskcode == "2")] | length' "$out/zap.json")"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  # Names and counts, and High risk pages without query or evidence: the
  # repository is public, so evidence and the full reports stay on the runner.
  { echo "### ZAP baseline ($target)"; echo; echo "Our site: High $high · Medium $medium. Other hosts: High $other_high · Medium $other_medium"; echo; echo '| Risk | Count | Where | Alert |'; echo '|---|---|---|---|';
    jq -r --arg h "$own_host" "$own_or_other"' .site[] | where($h) as $w | .alerts[] | "| \(.riskdesc) | \(.count) | \($w) | \(.name) [\(.pluginid)] |"' "$out/zap.json"
    if [ -n "$high_pages" ]; then echo; echo "High risk alert pages:"; echo; printf '%s\n' "$high_pages" | sed 's/^/- `/; s/$/`/'; fi
  } >> "$GITHUB_STEP_SUMMARY" || true
fi
if [ "$other_high" -gt 0 ]; then
  echo "::warning::ZAP found $other_high High risk alert type(s) on other hosts the pages load; reported, not blocking (we cannot change those pages)."
fi
if [ "$high" -gt 0 ]; then
  echo "::error::ZAP found $high High risk alert type(s). Run deploy/staging/zap-scan.sh against a local stack for the details."
  exit 1
fi
echo "OK: ZAP baseline found no High risk alerts on $own_host ($medium Medium alert type(s) reported; $other_medium on other hosts the pages load)"
