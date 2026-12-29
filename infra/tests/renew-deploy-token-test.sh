#!/usr/bin/env bash
# Runs renew-deploy-token.sh on a copy of the real infrastructure code against
# a stand-in Cloudflare API: the new token must be in the policy before the old
# one is deleted, and nothing else may change.
#   renew-deploy-token-test.sh staging|production
set -euo pipefail
env="${1:?usage: renew-deploy-token-test.sh staging|production}"
here="$(cd "$(dirname "$0")/.." && pwd)"
lab="$(mktemp -d)"
server=""
trap '[ -z "$server" ] || kill "$server" 2>/dev/null || true; rm -rf "$lab"' EXIT
mkdir -p "$lab/infra" "$lab/deploy"
cp -r "$here/$env" "$here/renew-deploy-token.sh" "$lab/infra/"
cp -r "$here/../deploy/." "$lab/deploy/"
cd "$lab/infra/$env"
rm -rf .terraform
printf 'terraform {\n  backend "local" {}\n}\n' > backend_override.tf

: > "$lab/events"
python3 "$here/tests/fake-cloudflare.py" "$lab/port" "$lab/events" & server=$!
for _ in $(seq 1 50); do [ -s "$lab/port" ] && break; sleep 0.1; done
CLOUDFLARE_BASE_URL="http://127.0.0.1:$(cat "$lab/port")"; export CLOUDFLARE_BASE_URL
# Made-up values: nothing here reaches a real service.
CLOUDFLARE_API_TOKEN="$(printf 'x%.0s' $(seq 40))"; export CLOUDFLARE_API_TOKEN
TF_VAR_hcloud_token="$(printf 'x%.0s' $(seq 64))"; export TF_VAR_hcloud_token
export TF_VAR_state_passphrase=test-only-placeholder-not-a-real-passphrase
export TF_VAR_admin_ssh_public_key="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPlaceholder test"
export TF_VAR_deploy_ssh_public_key="$TF_VAR_admin_ssh_public_key"
export TF_VAR_staging_allowed_emails='["test@example.com"]' TF_VAR_staff_emails='["test@example.com"]'
fail() { echo "FAIL: $1"; cat "$lab/events"; [ ! -e "$lab/out" ] || cat "$lab/out"; exit 1; }
quiet() { "$@" > "$lab/log" 2>&1 || { cat "$lab/log"; fail "$*"; }; }
secret() { tofu output -raw deploy_access_client_secret; }

quiet tofu init -no-color
# As today: made by the code before it knew the safe order.
cp main.tf "$lab/main.tf"
sed -i '/^  # The new token exists, and the policy admits it/,/^  }$/d' main.tf
quiet tofu apply -auto-approve -no-color -target=cloudflare_zero_trust_access_policy.deploy
cp "$lab/main.tf" main.tf
old="$(secret)"; : > "$lab/events"

../renew-deploy-token.sh > "$lab/out" 2>&1 || fail "the renewal did not finish"
[ "$(paste -sd, "$lab/events")" = "create service_tokens,update policies,delete service_tokens" ] || fail "wrong order"
[ "$(secret)" != "$old" ] || fail "the token is still the old one"
grep -q "New deploy token in place. It runs out on 20" "$lab/out" || fail "no date in the summary"
if grep -qF -e "$old" -e "$(secret)" "$lab/out"; then fail "a secret is in the log"; fi
echo "ok: $env: new token, policy changed, old token deleted, no secret in the log"

# It stops halfway: the old token is kept, and the next run finishes and tidies up.
touch "$lab/events.refuse-policy"; : > "$lab/events"
if ../renew-deploy-token.sh > "$lab/out" 2>&1; then fail "a refused policy change was ignored"; fi
[ "$(cat "$lab/events")" = "create service_tokens" ] || fail "the old token was deleted although the policy still needs it"
rm "$lab/events.refuse-policy"; : > "$lab/events"
../renew-deploy-token.sh > "$lab/out" 2>&1 || fail "the second run did not finish"
[ "$(grep -c '^delete service_tokens' "$lab/events")" = 2 ] || fail "an old token was left behind"
[ "$(sed -n 1,2p "$lab/events" | paste -sd,)" = "create service_tokens,update policies" ] || fail "wrong order in the second run"
echo "ok: $env: stopped halfway, the old token stayed; the next run finished"

kill "$server"; wait "$server" 2>/dev/null || true; server=""
old="$(secret)"
if ../renew-deploy-token.sh > "$lab/out" 2>&1; then fail "an unreachable Cloudflare was ignored"; fi
[ "$(secret)" = "$old" ] || fail "the stored token changed although nothing could be done"
echo "ok: $env: Cloudflare unreachable, nothing changed"
