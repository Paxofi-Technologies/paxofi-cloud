#!/usr/bin/env bash
# Replaces the Access service token the deploy workflows use (SA-6): a new
# token is made, the policy is changed to it, and only then the old one is
# deleted. Run by the infrastructure workflows from infra/<environment>, after
# `tofu init`. Its output goes to a PUBLIC log: names and dates only.
set -euo pipefail
token=cloudflare_zero_trust_access_service_token.deploy
policy=cloudflare_zero_trust_access_policy.deploy
logs="$(mktemp -d)"
trap 'rm -rf "$logs" renew.tfplan' EXIT

run_tofu() { # run_tofu <what> <arguments>
  local what="$1"; shift
  if ! tofu "$@" -no-color > "$logs/tofu.log" 2>&1; then
    echo "::error::$what failed. Redacted summary (IDs, IPs, hosts and URLs removed):"
    ./error-summary.sh "$logs/tofu.log"
    exit 1
  fi
}

# Only these two, whatever else in the code waits for an apply.
run_tofu "tofu plan" plan -out=renew.tfplan -lock-timeout=5m -replace="$token" -target="$token" -target="$policy"
tofu show -json renew.tfplan > "$logs/plan.json"
# A "deposed" old token is what a run that stopped halfway left to delete.
changes="$(jq -r '.resource_changes[]? | select(has("deposed") | not) | select(.change.actions | (. != ["no-op"] and . != ["read"])) | "\(.change.actions | join("+")) \(.address)"' "$logs/plan.json" | sort)"
echo "$changes"
expected="$(printf 'create+delete %s\nupdate %s\n' "$token" "$policy" | sort)"
if [ "$changes" != "$expected" ]; then
  echo "::error::The plan is not exactly a new token and its policy. Nothing was changed."
  exit 1
fi
run_tofu "tofu apply" apply -lock-timeout=5m renew.tfplan
expires="$(tofu output -raw deploy_access_expires_at)"
echo "New deploy token in place. It runs out on ${expires%%T*}. Run a deploy to prove it works."
