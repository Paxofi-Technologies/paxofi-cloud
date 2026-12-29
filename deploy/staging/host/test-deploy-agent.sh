#!/usr/bin/env bash
# Exercises the host deploy agent (paxoficloud-deploy) against real Docker:
# refused commands, input validation, first release, a broken release that
# must roll back, a second good release with pruning, and going back to the
# previous release on request.
#   BASE_TAG=<tag of locally built paxoficloud-php/nginx images> deploy/staging/host/test-deploy-agent.sh
set -euo pipefail

: "${BASE_TAG:?set BASE_TAG to the tag of the locally built images}"
here="$(cd "$(dirname "$0")" && pwd)"
agent="$here/paxoficloud-deploy"
root="$(mktemp -d)"
export PAXOFICLOUD_ROOT="$root"

A=$(printf 'a%.0s' {1..40}); B=$(printf 'b%.0s' {1..40}); C=$(printf 'c%.0s' {1..40})
run() { SSH_ORIGINAL_COMMAND="$1" "$agent"; }
fail() { echo "FAIL: $*" >&2; exit 1; }
# Reads all of stdin before matching, so the writer never gets SIGPIPE when grep -q
# stops at the first match; with pipefail that race failed good checks and could
# hide a forbidden match behind "&& fail".
has() { local input; input="$(cat)"; grep -q "$@" <<<"$input"; }
current() { cat "$root/var/lib/paxoficloud/current" 2>/dev/null || echo none; }
health() { curl -s --max-time 3 http://127.0.0.1:8080/health/ready || true; }

cleanup() {
  status=$?
  [ "$status" -ne 0 ] && tail -40 "$root/var/log/paxoficloud/deploy.log" 2>/dev/null
  APP_VERSION="$A" PAXOFICLOUD_ENV_DIR="$root/etc/paxoficloud" COMPOSE_PROFILES=mail \
    docker compose -p paxoficloud -f "$here/../compose.yaml" down -v >/dev/null 2>&1 || true
  rm -rf "$root"
  exit "$status"
}
trap cleanup EXIT

# The agent prunes every tag except the current and previous release, so each
# test version is derived from A just before it is used.
for repo in paxoficloud-php paxoficloud-nginx; do docker tag "$repo:$BASE_TAG" "$repo:$A"; docker tag "$repo:$BASE_TAG" "agent-test/$repo:base"; done

echo "== refused commands"
for bad in "" "rm -rf /" "release" "release ../../etc/passwd" "release $A extra" "status now" "rollback" "rollback $A" "staff-bootstrap now" "staff-reset-sign-in now"; do
  if run "$bad" 2>/dev/null; then fail "accepted: '$bad'"; fi
done

echo "== load validation"
echo "not gzip" | run load 2>/dev/null && fail "accepted a non-gzip stream"
docker tag "paxoficloud-php:$A" "evil-image:latest"
docker save evil-image:latest | gzip | run load 2>/dev/null && fail "accepted an unexpected image"
docker image inspect evil-image:latest >/dev/null 2>&1 && fail "unexpected image was not removed"

echo "== first release"
run "release $A" 2>/dev/null || fail "release A failed"
[ "$(health)" = '{"status":"healthy"}' ] || fail "A not healthy"
[ "$(current)" = "$A" ] || fail "current is not A"
# P-14: the release brought its own compose file, checked and kept per version.
cmp -s "$root/var/lib/paxoficloud/compose/$A.yaml" "$here/../compose.yaml" || fail "A's compose file was not taken from its image"
[ "$(stat -c %a "$root/var/lib/paxoficloud/compose/$A.yaml")" = 600 ] || fail "the kept compose file is not 0600"
grep -qiE 'password=' "$root/var/log/paxoficloud/deploy.log" && fail "a password reached the deploy log"
[ "$(stat -c %a "$root/etc/paxoficloud/app.env")" = 600 ] || fail "app.env is not 0600"
[ "$(stat -c %a "$root/etc/paxoficloud/owner.env")" = 600 ] || fail "owner.env is not 0600"
grep -qx 'DB_USERNAME=paxoficloud_app' "$root/etc/paxoficloud/app.env" || fail "app.env does not use the runtime database user"
owner_secret="$(sed -n 's/^DB_PASSWORD=//p' "$root/etc/paxoficloud/owner.env")"
grep -qF -- "$owner_secret" "$root/etc/paxoficloud/app.env" && fail "the owner password is in app.env"
grep -qF -- "$owner_secret" "$root/var/log/paxoficloud/deploy.log" && fail "the owner password reached the deploy log"
grep -q 'Runtime grants applied' "$root/var/log/paxoficloud/deploy.log" || fail "db:grants did not run"
for f in outbox-public.env outbox-secret.env mail-providers.env web.env identity-keys.env contact-data-keys.env credential-intake-public.env credential-intake-secret.env provider-credential-keys.env payments-intake-public.env payments-intake-secret.env payments-credential-keys.env payments-webhook-keys.env; do
  [ "$(stat -c %a "$root/etc/paxoficloud/$f")" = 600 ] || fail "$f is not 0600"
done
grep -qE '^CREDENTIAL_INTAKE_PUBLIC_KEY=[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/credential-intake-public.env" || fail "credential intake public key not generated"
grep -qE '^PROVIDER_CREDENTIAL_KEYS=k1:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/provider-credential-keys.env" || fail "provider credential KEK not generated"
grep -qE '^CONTACT_DATA_KEYS=k1:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/contact-data-keys.env" || fail "contact data key ring not generated"
grep -qE '^PAYMENTS_INTAKE_PUBLIC_KEY=[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/payments-intake-public.env" || fail "payments intake public key not generated"
grep -qE '^PAYMENTS_CREDENTIAL_KEYS=k1:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/payments-credential-keys.env" || fail "payments key ring not generated"
cmp -s "$root/etc/paxoficloud/payments-credential-keys.env" "$root/etc/paxoficloud/provider-credential-keys.env" && fail "payments and provider key rings are the same"
grep -qE '^PAYMENTS_WEBHOOK_KEYS=k1:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/payments-webhook-keys.env" || fail "webhook key ring not generated"
[ "$(sed -n 's/^PAYMENTS_WEBHOOK_KEYS=//p' "$root/etc/paxoficloud/payments-webhook-keys.env")" != "$(sed -n 's/^PAYMENTS_CREDENTIAL_KEYS=//p' "$root/etc/paxoficloud/payments-credential-keys.env")" ] || fail "webhook and payments key rings are the same"
for f in contact-data-keys.env credential-intake-secret.env provider-credential-keys.env payments-intake-secret.env payments-credential-keys.env payments-webhook-keys.env; do
  value="$(head -n1 "$root/etc/paxoficloud/$f" | cut -d= -f2-)"
  grep -qF -- "${value#k1:}" "$root/var/log/paxoficloud/deploy.log" && fail "a value from $f reached the deploy log"
done
docker ps --format '{{.Names}}' | has provider-worker || fail "provider worker did not start"
docker ps --format '{{.Names}}' | has payments-worker || fail "payments worker did not start"
docker ps --format '{{.Names}}' | has payments-web || fail "payments-web did not start"
grep -qE '^EMAIL_OUTBOX_PUBLIC_KEY=[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/outbox-public.env" || fail "outbox public key not generated"
grep -qE '^MFA_SECRET_KEYS=k1:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/identity-keys.env" || fail "MFA key ring not generated"
grep -qE '^MFA_RECOVERY_KEY=[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/identity-keys.env" || fail "MFA recovery key not generated"
mfa_key="$(sed -n 's/^MFA_RECOVERY_KEY=//p' "$root/etc/paxoficloud/identity-keys.env")"
grep -qF -- "$mfa_key" "$root/var/log/paxoficloud/deploy.log" && fail "an MFA key reached the deploy log"
secret_key="$(cut -d= -f2- "$root/etc/paxoficloud/outbox-secret.env")"
grep -qF -- "$secret_key" "$root/var/log/paxoficloud/deploy.log" && fail "the outbox secret key reached the deploy log"
docker ps --format '{{.Names}}' | has mail-worker && fail "mail worker started without a provider token"
status_out="$(run status 2>/dev/null)" || fail "status failed"
grep -qx 'mail worker=disabled provider=default failover=default allowlist_entries=0' <<<"$status_out" || fail "status did not report the disabled mail worker"
grep -q '^outbox pending=0 sending=0 sent=0 dead=0$' <<<"$status_out" || fail "status did not report the outbox"

echo "== broken release rolls back"
docker tag "paxoficloud-php:$A" "paxoficloud-php:$B"
printf 'FROM paxoficloud-nginx:%s\nRUN sed -i "s#try_files /index.php =404;#return 503;#" /etc/nginx/conf.d/paxoficloud.conf\n' "$A" \
  | docker build -q -t "paxoficloud-nginx:$B" - >/dev/null
docker save "paxoficloud-php:$B" "paxoficloud-nginx:$B" | gzip | run load 2>/dev/null || fail "load B failed"
if run "release $B" 2>/dev/null; then fail "broken release B reported success"; fi
[ "$(health)" = '{"status":"healthy"}' ] || fail "service not healthy after rollback"
[ "$(current)" = "$A" ] || fail "current changed after a failed release"
grep -q "rolled back to $A" "$root/var/log/paxoficloud/deploy.log" || fail "no rollback recorded"

echo "== a compose file asking for host access is refused before anything starts (D-13)"
D=$(printf 'd%.0s' {1..40})
ctx="$(mktemp -d)"
sed 's/^  payments-web:$/  payments-web:\n    privileged: true/' "$here/../compose.yaml" > "$ctx/compose.yaml"
grep -q 'privileged: true' "$ctx/compose.yaml" || fail "test setup: privileged service not written"
printf 'FROM paxoficloud-php:%s\nCOPY compose.yaml /app/deploy/compose.yaml\n' "$A" | docker build -q -t "paxoficloud-php:$D" -f - "$ctx" >/dev/null
rm -rf "$ctx"
docker tag "paxoficloud-nginx:$A" "paxoficloud-nginx:$D"
if run "release $D" 2>/dev/null; then fail "a privileged compose file was accepted"; fi
grep -q "compose file of $D asks for host-level access; refused" "$root/var/log/paxoficloud/deploy.log" || fail "no refusal recorded for the privileged compose file"
[ -e "$root/var/lib/paxoficloud/compose/$D.yaml" ] && fail "the refused compose file was kept"
[ "$(current)" = "$A" ] || fail "current changed after a refused compose file"
[ "$(health)" = '{"status":"healthy"}' ] || fail "the running release was disturbed by the refused compose file"
docker image rm "paxoficloud-php:$D" "paxoficloud-nginx:$D" >/dev/null 2>&1 || true

echo "== mail secrets"
printf 'FOO=bar\n' | run mail-secrets 2>/dev/null && fail "accepted an unknown secret name"
printf 'POSTMARK_SERVER_TOKEN=a b;rm -rf /\n' | run mail-secrets 2>/dev/null && fail "accepted a malformed token"
printf 'SMTP_PORT=25\n' | run mail-secrets 2>/dev/null && fail "accepted SMTP port 25"
printf 'SMTP_HOST=10.0.0.1\n' | run mail-secrets 2>/dev/null && fail "accepted an IP literal as SMTP host"
printf 'SMTP_HOST=mail.example.invalid;id\n' | run mail-secrets 2>/dev/null && fail "accepted an SMTP host with shell characters"
printf 'SMTP_PASSWORD=has space\n' | run mail-secrets 2>/dev/null && fail "accepted an SMTP password with a space"
printf 'SMTP_TLS_NAME=example.invalid;id\n' | run mail-secrets 2>/dev/null && fail "accepted an SMTP TLS name with shell characters"
printf 'EMAIL_PROVIDER=sendmail\n' | run mail-secrets 2>/dev/null && fail "accepted an unknown EMAIL_PROVIDER"
printf 'EMAIL_FAILOVER_PROVIDER=sendmail\n' | run mail-secrets 2>/dev/null && fail "accepted an unknown EMAIL_FAILOVER_PROVIDER"
printf 'BREVO_API_KEY=xsmtpsib-not-an-api-key\n' | run mail-secrets 2>/dev/null && fail "accepted a Brevo SMTP key as the API key"
printf 'BREVO_SMTP_KEY=xkeysib-not-an-smtp-key\n' | run mail-secrets 2>/dev/null && fail "accepted a Brevo API key as the SMTP key"
[ -s "$root/etc/paxoficloud/mail-providers.env" ] && fail "a refused update was written"
# Own SMTP server as primary, Brevo's API and Brevo's relay stored beside it
# and Brevo's relay as the failover (E-14), and a password full
# of characters an env file could misread. Postmark/Resend stay empty.
password="p\$a\"s#s'w0rd-$(openssl rand -hex 8)"
brevo_key="xkeysib-$(openssl rand -hex 32)-$(openssl rand -hex 8)"
brevo_smtp_key="xsmtpsib-$(openssl rand -hex 32)-$(openssl rand -hex 8)"
printf 'POSTMARK_SERVER_TOKEN=\nRESEND_API_KEY=\nBREVO_API_KEY=%s\nSMTP_HOST=mail.example.invalid\nSMTP_PORT=465\nSMTP_USERNAME=no-reply@example.invalid\nSMTP_PASSWORD=%s\nSMTP_TLS_NAME=example.invalid\nEMAIL_PROVIDER=smtp\nEMAIL_RECIPIENT_ALLOWLIST=@example.invalid\nEMAIL_FAILOVER_PROVIDER=brevo-smtp\nBREVO_SMTP_LOGIN=relay@smtp-brevo.invalid\nBREVO_SMTP_KEY=%s\n' "$brevo_key" "$password" "$brevo_smtp_key" \
  | run mail-secrets 2>/dev/null || fail "mail-secrets refused valid SMTP input"
providers="$root/etc/paxoficloud/mail-providers.env"
[ "$(stat -c %a "$providers")" = 600 ] || fail "mail-providers.env is not 0600"
grep -qxF "SMTP_PASSWORD_B64=$(printf '%s' "$password" | base64 -w0)" "$providers" || fail "SMTP password not stored base64-encoded"
grep -qF -- "$password" "$providers" && fail "SMTP password stored in plain text"
grep -qF -- "$password" "$root/var/log/paxoficloud/deploy.log" && fail "the SMTP password reached the deploy log"
grep -qF -- "$brevo_key" "$root/var/log/paxoficloud/deploy.log" && fail "the Brevo API key reached the deploy log"
grep -qF -- "$brevo_smtp_key" "$root/var/log/paxoficloud/deploy.log" && fail "the Brevo SMTP key reached the deploy log"

echo "== web secrets"
printf 'EMAIL_PROVIDER=smtp\n' | run web-secrets 2>/dev/null && fail "web-secrets accepted a mail setting"
printf 'TURNSTILE_SECRET_KEY=abc def;id\n' | run web-secrets 2>/dev/null && fail "web-secrets accepted a malformed key"
printf 'EMAIL_WEBHOOK_BREVO_TOKEN=tooshort\n' | run web-secrets 2>/dev/null && fail "web-secrets accepted a short webhook token"
printf 'EMAIL_WEBHOOK_RESEND_SECRET=not-a-svix-secret-aaaaaaaaaaaaaaaa\n' | run web-secrets 2>/dev/null && fail "web-secrets accepted a malformed Resend secret"
printf 'BREVO_API_KEY=xkeysib-%s\n' "$(openssl rand -hex 20)" | run web-secrets 2>/dev/null && fail "web-secrets accepted a sending key"
[ -s "$root/etc/paxoficloud/web.env" ] && fail "a refused web update was written"
turnstile="0x4AAAAAAA$(openssl rand -hex 12)"
brevo_hook="$(openssl rand -hex 24)"
postmark_hook="$(openssl rand -hex 24)"
resend_hook="whsec_$(openssl rand -base64 24)"
printf 'TURNSTILE_SITE_KEY=0x4AAAAAAAsitekey01\nTURNSTILE_SECRET_KEY=%s\nEMAIL_WEBHOOK_BREVO_TOKEN=%s\nEMAIL_WEBHOOK_POSTMARK_SECRET=%s\nEMAIL_WEBHOOK_RESEND_SECRET=%s\n' \
  "$turnstile" "$brevo_hook" "$postmark_hook" "$resend_hook" | run web-secrets 2>/dev/null || fail "web-secrets refused valid keys"
[ "$(stat -c %a "$root/etc/paxoficloud/web.env")" = 600 ] || fail "web.env is not 0600"
grep -qxF "TURNSTILE_SECRET_KEY=$turnstile" "$root/etc/paxoficloud/web.env" || fail "Turnstile secret not stored"
grep -qF -- "$turnstile" "$root/var/log/paxoficloud/deploy.log" && fail "the Turnstile secret reached the deploy log"
grep -qxF "EMAIL_WEBHOOK_RESEND_SECRET=$resend_hook" "$root/etc/paxoficloud/web.env" || fail "Resend webhook secret not stored"
for hook in "$brevo_hook" "$postmark_hook" "$resend_hook"; do
  grep -qF -- "$hook" "$root/var/log/paxoficloud/deploy.log" && fail "an email webhook secret reached the deploy log"
done

echo "== staff bootstrap (§6.19)"
printf 'EMAIL=ada@example.invalid\nNAME=Ada $(id)\n' | run staff-bootstrap 2>/dev/null && fail "staff-bootstrap accepted a shell-looking name"
printf 'EMAIL=not-an-email\nNAME=Ada Lovelace\n' | run staff-bootstrap 2>/dev/null && fail "staff-bootstrap accepted a malformed email"
printf 'EMAIL=ada@example.invalid\nROLE=super_admin\n' | run staff-bootstrap 2>/dev/null && fail "staff-bootstrap accepted an unknown setting"
printf 'NAME=Ada Lovelace\n' | run staff-bootstrap 2>/dev/null && fail "staff-bootstrap ran without an email"
bootstrap_out="$(printf 'EMAIL=first-admin@example.invalid\nNAME=Ada Lovelace\n' | run staff-bootstrap 2>&1)" || fail "staff-bootstrap refused a valid first admin"
grep -q 'invitation queued' <<<"$bootstrap_out" || fail "staff-bootstrap did not report the invitation"
# While the first admin has not finished setup, a re-run re-issues the invitation to the same member.
reissue_out="$(printf 'EMAIL=first-admin@example.invalid\nNAME=Ada Lovelace\n' | run staff-bootstrap 2>&1)" || fail "a second bootstrap did not re-issue the pending invitation"
grep -q 'invitation queued' <<<"$reissue_out" || fail "the re-issued bootstrap did not report the invitation"
# The staff_id lines are written to the deploy log, not to the agent's output.
staff_ids="$(grep -o 'staff_id=[0-9a-f]*' "$root/var/log/paxoficloud/deploy.log" || true)"
[ "$(wc -l <<<"$staff_ids")" = 2 ] || fail "expected two bootstrap invitations in the deploy log"
[ "$(sort -u <<<"$staff_ids" | wc -l)" = 1 ] || fail "the re-issued bootstrap created a different staff member"
grep -qF 'first-admin@example.invalid' <<<"$reissue_out" && fail "the re-issued bootstrap printed the email address"
grep -qF 'first-admin@example.invalid' <<<"$bootstrap_out" && fail "staff-bootstrap printed the email address"
grep -qF 'first-admin@example.invalid' "$root/var/log/paxoficloud/deploy.log" && fail "the email address reached the deploy log"

echo "== staff sign-in reset (§6.30)"
printf 'EMAIL=not-an-email\n' | run staff-reset-sign-in 2>/dev/null && fail "staff-reset-sign-in accepted a malformed email"
printf 'EMAIL=ada@example.invalid\nNAME=Ada\n' | run staff-reset-sign-in 2>/dev/null && fail "staff-reset-sign-in accepted an unknown setting"
printf '' | run staff-reset-sign-in 2>/dev/null && fail "staff-reset-sign-in ran without an email"
# The first admin has not finished setup (still invited), so the app refuses: exit 2.
reset_rc=0; reset_out="$(printf 'EMAIL=first-admin@example.invalid\n' | run staff-reset-sign-in 2>&1)" || reset_rc=$?
[ "$reset_rc" = 2 ] || fail "staff-reset-sign-in did not refuse a member who is not active (exit $reset_rc)"
grep -q 'staff-reset-sign-in: refused: not_active (' <<<"$reset_out" || fail "staff-reset-sign-in did not say why it refused"
grep -qF 'first-admin@example.invalid' <<<"$reset_out" && fail "staff-reset-sign-in printed the email address"
grep -qF 'first-admin@example.invalid' "$root/var/log/paxoficloud/deploy.log" && fail "the reset address reached the deploy log"

echo "== new encryption keys for the stored provider and gateway keys (SA-3)"
run rotate-keys 2>/dev/null && fail "rotate-keys ran without a key ring"
run "rotate-keys identity" 2>/dev/null && fail "rotate-keys accepted an unknown key ring"
ring="$root/etc/paxoficloud/provider-credential-keys.env"
in_worker() { docker exec -i "$(docker ps --filter "name=paxoficloud-$1-1" --format '{{.Names}}' | head -n1)" php bin/paxoficloud "${@:2}"; }
key_of() { sed -n 's/^PROVIDER_CREDENTIAL_KEYS=\([^,]*\).*/\1/p' "$ring"; }
printf 'agent-test-token-0123456789\n' | in_worker provider-worker credentials:set hetzner-staging hetzner staging read-write "$(date -u -d '+200 days' +%F)" >/dev/null || fail "test setup: no credential stored"
first="$(key_of)"
run "rotate-keys provider" 2>/dev/null || fail "rotate-keys provider failed"
second="$(key_of)"
grep -qE '^PROVIDER_CREDENTIAL_KEYS=k2:[A-Za-z0-9+/]{43}=$' "$ring" && grep -qx 'PROVIDER_CREDENTIAL_ACTIVE_KEY=k2' "$ring" || fail "the provider ring is not the new key alone"
[ "$(stat -c %a "$ring")" = 600 ] || fail "the rotated provider ring is not 0600"
in_worker provider-worker credentials:list | has 'hetzner-staging.* k2 ' || fail "the stored key is not on the new encryption key"
# A row the old key cannot open: nothing may be lost, and a second run goes on with the same new key.
printf 'PROVIDER_CREDENTIAL_KEYS=k2:%s\nPROVIDER_CREDENTIAL_ACTIVE_KEY=k2\n' "$(openssl rand -base64 32)" > "$ring"
run "rotate-keys provider" 2>/dev/null && fail "rotate-keys reported success although a row could not be read"
third="$(key_of)"
grep -qE '^PROVIDER_CREDENTIAL_KEYS=k3:[^,]+,k2:[^,]+$' "$ring" || fail "a failed rotation did not keep both keys"
printf 'PROVIDER_CREDENTIAL_KEYS=%s,%s\nPROVIDER_CREDENTIAL_ACTIVE_KEY=k3\n' "$third" "$second" > "$ring"
run "rotate-keys provider" 2>/dev/null || fail "rotate-keys did not go on after a failure"
[ "$(sed -n 's/^PROVIDER_CREDENTIAL_KEYS=//p' "$ring")" = "$third" ] || fail "the second run did not keep the same new key"
in_worker provider-worker credentials:list | has 'hetzner-staging.* k3 ' || fail "the stored key is not on the third encryption key"
before="$(cat "$root/etc/paxoficloud/payments-credential-keys.env")"
webhook_before="$(cat "$root/etc/paxoficloud/payments-webhook-keys.env")"
run "rotate-keys payments" 2>/dev/null || fail "rotate-keys payments failed"
grep -qE '^PAYMENTS_CREDENTIAL_KEYS=k2:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/payments-credential-keys.env" || fail "the payments ring is not the new key alone"
env_of() { docker exec "$(docker ps --filter "name=paxoficloud-$1-1" --format '{{.Names}}' | head -n1)" printenv "$2"; }
[ "$(env_of payments-worker PAYMENTS_CREDENTIAL_ACTIVE_KEY)" = k2 ] || fail "payments-worker did not get the new payments key"
# WK-2, WK-5: a new webhook ring too, in both, and never the payments ring in payments-web.
grep -qE '^PAYMENTS_WEBHOOK_KEYS=k2:[A-Za-z0-9+/]{43}=$' "$root/etc/paxoficloud/payments-webhook-keys.env" || fail "the webhook ring is not the new key alone"
[ "$(stat -c %a "$root/etc/paxoficloud/payments-webhook-keys.env")" = 600 ] || fail "the rotated webhook ring is not 0600"
for service in payments-worker payments-web; do
  [ "$(env_of "$service" PAYMENTS_WEBHOOK_ACTIVE_KEY)" = k2 ] || fail "$service did not get the new webhook key"
done
env_of payments-web PAYMENTS_CREDENTIAL_KEYS >/dev/null && fail "payments-web holds the payments key ring"
webhook_after="$(cat "$root/etc/paxoficloud/payments-webhook-keys.env")"
for value in "$first" "$second" "$third" "$before" "$webhook_before" "$webhook_after" agent-test-token-0123456789; do
  value="$(head -n1 <<<"$value")"; grep -qF -- "${value##*:}" "$root/var/log/paxoficloud/deploy.log" && fail "a key reached the deploy log"
done
[ "$(health)" = '{"status":"healthy"}' ] || fail "the site is not healthy after new keys"

echo "== second release and pruning"
for repo in paxoficloud-php paxoficloud-nginx; do docker tag "$repo:$A" "$repo:$C"; done
run "release $C" 2>/dev/null || fail "release C failed"
[ "$(current)" = "$C" ] || fail "current is not C"
[ "$(cat "$root/var/lib/paxoficloud/previous")" = "$A" ] || fail "previous is not A"
docker image inspect "paxoficloud-nginx:$B" >/dev/null 2>&1 && fail "old image B was not pruned"
docker image inspect "paxoficloud-php:$A" >/dev/null 2>&1 || fail "previous image A was pruned"
[ -f "$root/var/lib/paxoficloud/compose/$A.yaml" ] && [ -f "$root/var/lib/paxoficloud/compose/$C.yaml" ] || fail "the current or previous compose file was pruned"
[ -e "$root/var/lib/paxoficloud/compose/$B.yaml" ] && fail "the compose file of pruned release B was kept"
worker="$(docker ps --filter name=paxoficloud-mail-worker --format '{{.Names}}' | head -n1)"
[ -n "$worker" ] || fail "mail worker did not start once an SMTP relay was delivered"
[ "$(docker exec "$worker" php -r 'echo base64_decode(getenv("SMTP_PASSWORD_B64"), true);')" = "$password" ] \
  || fail "the worker did not receive the exact SMTP password"

echo "== going back to the previous release (§12)"
serving() { docker ps --filter "name=paxoficloud-php-1" --format '{{.Image}}'; }
containers() { docker ps -q --no-trunc --filter label=com.docker.compose.project=paxoficloud | sort; }
# Images of version $1 made from the base image; the php one with the Dockerfile lines on stdin.
derive() {
  { printf 'FROM agent-test/paxoficloud-php:base\nUSER root\n'; cat; printf '\nUSER www-data\n'; } | docker build -q -t "paxoficloud-php:$1" - >/dev/null
  docker tag agent-test/paxoficloud-nginx:base "paxoficloud-nginx:$1"
}
run "rollback $A" 2>/dev/null && fail "rollback accepted a version"
[ "$(current)" = "$C" ] || fail "a refused rollback changed the release"
run rollback 2>/dev/null || fail "rollback from C to A failed"
[ "$(health)" = '{"status":"healthy"}' ] || fail "not healthy after going back"
[ "$(current)" = "$A" ] || fail "current is not A after going back"
[ "$(serving)" = "paxoficloud-php:$A" ] || fail "the containers are not those of A after going back"
[ -e "$root/var/lib/paxoficloud/previous" ] && fail "a rollback left a release to go on to"
if run rollback 2>/dev/null; then fail "a second rollback was accepted"; fi
[ "$(current)" = "$A" ] || fail "the refused second rollback changed the release"

# E only adds a table, so A can live with it. G removes a column, so E cannot live with G.
E=$(printf 'e%.0s' {1..40}); G=$(printf '9%.0s' {1..40})
# As every release must, both give their new table a runtime grant policy. They also take away a right A has.
policy="sed -i \"s/^        'accounts' => self::CRUD,/        'accounts' => ['SELECT'], 'agent_test_one' => self::CRUD,/\" src/Infrastructure/Database/RuntimeGrants.php && grep -q agent_test_one src/Infrastructure/Database/RuntimeGrants.php"
one="$policy && printf 'CREATE TABLE agent_test_one (id INT NOT NULL PRIMARY KEY, spare INT NULL);' > migrations/9001_agent_test_one.sql"
# May the runtime user do $1 on table $2? (0 = yes)
granted() {
  docker exec "$(docker ps --filter name=paxoficloud-php-1 --format '{{.Names}}')" php -r '
    $db = new PDO(getenv("DB_DSN"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
    $held = implode("\n", $db->query("SHOW GRANTS")->fetchAll(PDO::FETCH_COLUMN));
    exit(preg_match("/^GRANT [^\n]*\\b" . $argv[1] . "\\b[^\n]* ON `[^`]+`\\.`" . $argv[2] . "`/m", $held) === 1 ? 0 : 1);' "$1" "$2"
}
granted UPDATE accounts || fail "test setup: A should be allowed to update accounts"
two="printf 'ALTER TABLE agent_test_one DROP COLUMN spare;' > migrations/9002_agent_test_two.sql"
derive "$E" <<<"RUN $one"
run "release $E" 2>/dev/null || fail "release E failed"
granted UPDATE accounts && fail "test setup: E should have taken the right away"
granted SELECT agent_test_one || fail "test setup: E should read its own table"
if run "release $A" 2>/dev/null; then fail "test setup: a normal release of A should be refused after E migrated"; fi
run rollback 2>/dev/null || fail "rollback over an added table failed"
[ "$(serving)" = "paxoficloud-php:$A" ] && [ "$(health)" = '{"status":"healthy"}' ] || fail "A is not serving after going back over an added table"
granted UPDATE accounts || fail "going back did not return the access rights of A"
granted SELECT agent_test_one && fail "A was given access to a table it does not know"
run "release $E" 2>/dev/null || fail "E could not be released again after a rollback"
derive "$G" <<<"RUN $one && $two"
run "release $G" 2>/dev/null || fail "release G failed"
before="$(containers)"
rc=0; out="$(run rollback 2>&1)" || rc=$?
[ "$rc" = 2 ] || fail "a rollback over a removed column was not refused (exit $rc)"
grep -q '(9002_agent_test_two); nothing changed' <<<"$out" || fail "the refusal does not name the migration"
[ "$(current)" = "$G" ] && [ "$(cat "$root/var/lib/paxoficloud/previous")" = "$E" ] || fail "a refused rollback changed the recorded releases"
[ "$(containers)" = "$before" ] || fail "a refused rollback touched a container"

# The previous release no longer starts: the newer one must come back.
F=$(printf 'f%.0s' {1..40})
for repo in paxoficloud-php paxoficloud-nginx; do docker tag "$repo:$G" "$repo:$F"; done
run "release $F" 2>/dev/null || fail "release F failed"
printf 'FROM agent-test/paxoficloud-nginx:base\nRUN sed -i "s#try_files /index.php =404;#return 503;#" /etc/nginx/conf.d/paxoficloud.conf\n' \
  | docker build -q -t "paxoficloud-nginx:$G" - >/dev/null
if run rollback 2>/dev/null; then fail "a rollback to a broken release reported success"; fi
[ "$(health)" = '{"status":"healthy"}' ] && [ "$(serving)" = "paxoficloud-php:$F" ] || fail "the newer release did not come back"
[ "$(current)" = "$F" ] || fail "current changed after a failed rollback"
grep -q "rollback: $F is serving again" "$root/var/log/paxoficloud/deploy.log" || fail "the return to the newer release was not recorded"

echo "== status shows mail diagnostics without values"
status_out="$(run status 2>/dev/null)" || fail "status failed"
grep -qx 'mail worker=enabled provider=smtp failover=brevo-smtp allowlist_entries=1' <<<"$status_out" || fail "status did not report the SMTP mail worker"
grep -q '^mail settings set: .*BREVO_API_KEY SMTP_HOST SMTP_PORT SMTP_USERNAME SMTP_PASSWORD_B64 SMTP_TLS_NAME EMAIL_PROVIDER EMAIL_RECIPIENT_ALLOWLIST EMAIL_FAILOVER_PROVIDER BREVO_SMTP_LOGIN BREVO_SMTP_KEY' <<<"$status_out" \
  || fail "status did not list the configured mail settings"
grep -q 'POSTMARK_SERVER_TOKEN' <<<"$status_out" && fail "status listed an empty setting"
grep -q '^outbox ' <<<"$status_out" || fail "status did not report the outbox"
for leak in "$password" "$(printf '%s' "$password" | base64 -w0)" "$brevo_key" "$brevo_smtp_key" example.invalid; do
  grep -qF -- "$leak" <<<"$status_out" && fail "status printed a mail setting value"
done

echo "== a host whose secrets predate the runtime database user refuses to release (§6.22)"
mv "$root/etc/paxoficloud/owner.env" "$root/etc/paxoficloud/owner.env.bak"
if run "release $(current)" 2>/dev/null; then fail "released without owner.env"; fi
grep -q 'secrets predate the runtime database user' "$root/var/log/paxoficloud/deploy.log" || fail "no clear refusal recorded"
mv "$root/etc/paxoficloud/owner.env.bak" "$root/etc/paxoficloud/owner.env"
[ "$(health)" = '{"status":"healthy"}' ] || fail "the running release was disturbed by the refused one"

echo "== production host (§10)"
# A second, empty host root whose environment file says production. The staging
# stack is taken down first: both use the project name and port 8080.
APP_VERSION="$A" PAXOFICLOUD_ENV_DIR="$root/etc/paxoficloud" COMPOSE_PROFILES=mail \
  docker compose -p paxoficloud -f "$here/../compose.yaml" down -v >/dev/null 2>&1 || true
staging_root="$root"
root="$(mktemp -d)"; export PAXOFICLOUD_ROOT="$root"
install -d "$root/etc/paxoficloud-deploy"
printf 'staging\n' | run "switch registrar-writes on" 2>/dev/null && fail "switch accepted on a staging host"
printf 'BACKUP_S3_BUCKET=x\n' | run backup-config 2>/dev/null && fail "backup-config accepted on a staging host"
run backup-now 2>/dev/null && fail "backup-now accepted on a staging host"
printf 'prod\n' > "$root/etc/paxoficloud-deploy/environment"
run status 2>/dev/null && fail "an unknown environment value was accepted"
printf 'production\n' > "$root/etc/paxoficloud-deploy/environment"
P=$(printf 'e%.0s' {1..40})
for repo in paxoficloud-php paxoficloud-nginx; do docker tag "agent-test/$repo:base" "$repo:$P"; done
# Production refuses to start without Turnstile keys (§6.12), so they come first, as in the workflow.
printf 'TURNSTILE_SITE_KEY=1x00000000000000000000AA\nTURNSTILE_SECRET_KEY=1x0000000000000000000000000000000AA\n' | run web-secrets 2>/dev/null || fail "production web-secrets failed"
run "switch registrar-writes on" 2>/dev/null && fail "switch accepted with no release running"
run "release $P" 2>/dev/null || fail "production release failed"
[ "$(health)" = '{"status":"healthy"}' ] || fail "production release not healthy"
cmp -s "$root/var/lib/paxoficloud/compose/$P.yaml" "$here/../../production/compose.yaml" || fail "the production host did not take the production compose file"
php_id="$(docker ps --filter name=paxoficloud-php --format '{{.Names}}' | grep -E 'paxoficloud-php-[0-9]+$' | head -n1)"
[ "$(docker exec "$php_id" printenv APP_ENV)" = production ] || fail "production host does not run APP_ENV=production"
status_out="$(run status 2>/dev/null)" || fail "production status failed"
grep -qx 'environment=production' <<<"$status_out" || fail "status does not name the environment"
grep -qx 'registrar-writes=off dns-writes=off hosting-writes=off hosting-deletions=off' <<<"$status_out" || fail "status does not show the switches off"
run "switch registrar-writes maybe" 2>/dev/null && fail "switch accepted an unknown state"
run "switch payments on" 2>/dev/null && fail "switch accepted an unknown switch"
run "switch registrar-writes on" 2>/dev/null || fail "switch registrar-writes on failed"
[ "$(stat -c %a "$root/etc/paxoficloud/registrar-writes.env")" = 600 ] || fail "registrar-writes.env is not 0600"
[ "$(cat "$root/etc/paxoficloud/registrar-writes.env")" = 'REGISTRAR_WRITES=enabled' ] || fail "registrar-writes.env has unexpected content"
worker="$(docker ps --filter name=paxoficloud-provider-worker --format '{{.Names}}' | head -n1)"
[ "$(docker exec "$worker" printenv REGISTRAR_WRITES)" = enabled ] || fail "the provider worker did not get the registrar switch"
docker exec "$php_id" printenv REGISTRAR_WRITES >/dev/null 2>&1 && fail "the registrar switch reached the web tier"
[ "$(health)" = '{"status":"healthy"}' ] || fail "switching recreated more than the provider worker"
run status 2>/dev/null | has -x 'registrar-writes=on dns-writes=off hosting-writes=off hosting-deletions=off' || fail "status does not show the registrar switch on"
run "switch registrar-writes off" 2>/dev/null || fail "switch registrar-writes off failed"
run "switch hosting-writes on" 2>/dev/null || fail "switch hosting-writes on failed"
[ "$(cat "$root/etc/paxoficloud/hosting-writes.env")" = 'HOSTING_WRITES=enabled' ] || fail "hosting-writes.env has unexpected content"
worker="$(docker ps --filter name=paxoficloud-provider-worker --format '{{.Names}}' | head -n1)"
[ "$(docker exec "$worker" printenv HOSTING_WRITES)" = enabled ] || fail "the provider worker did not get the hosting switch"
run "switch hosting-writes off" 2>/dev/null || fail "switch hosting-writes off failed"
run "switch hosting-deletions on" 2>/dev/null || fail "switch hosting-deletions on failed"
[ "$(cat "$root/etc/paxoficloud/hosting-deletions.env")" = 'HOSTING_DELETIONS=enabled' ] || fail "hosting-deletions.env has unexpected content"
run "switch hosting-deletions off" 2>/dev/null || fail "switch hosting-deletions off failed"
[ -e "$root/etc/paxoficloud/registrar-writes.env" ] && fail "registrar-writes.env was not removed"
worker="$(docker ps --filter name=paxoficloud-provider-worker --format '{{.Names}}' | head -n1)"
docker exec "$worker" printenv REGISTRAR_WRITES >/dev/null 2>&1 && fail "the provider worker kept the registrar switch"
grep -q 'switch: registrar-writes off' "$root/var/log/paxoficloud/deploy.log" || fail "the switch was not logged"
echo "== going back on a production host turns the real changes off first (§12, RB-5)"
Q=$(printf 'd%.0s' {1..40})
for repo in paxoficloud-php paxoficloud-nginx; do docker tag "agent-test/$repo:base" "$repo:$Q"; done
run "release $Q" 2>/dev/null || fail "second production release failed"
for name in registrar-writes hosting-writes hosting-deletions; do run "switch $name on" 2>/dev/null || fail "switch $name on failed"; done
run rollback 2>/dev/null || fail "production rollback failed"
[ "$(current)" = "$P" ] && [ "$(health)" = '{"status":"healthy"}' ] || fail "production is not serving the previous release"
run status 2>/dev/null | has -x 'registrar-writes=off dns-writes=off hosting-writes=off hosting-deletions=off' || fail "a rollback left a switch on"
worker="$(docker ps --filter name=paxoficloud-provider-worker --format '{{.Names}}' | head -n1)"
[ -n "$worker" ] || fail "the provider worker is not running after a rollback"
for name in REGISTRAR_WRITES HOSTING_WRITES HOSTING_DELETIONS; do
  docker exec "$worker" printenv "$name" >/dev/null 2>&1 && fail "the provider worker kept $name after a rollback"
done
echo "== production backup settings (PR-10)"
age_pub="age1$(printf 'q%.0s' {1..58})"
r2_secret="$(openssl rand -hex 32)"
printf 'BACKUP_S3_ENDPOINT=https://x.invalid\n' | run backup-config 2>/dev/null && fail "backup-config accepted incomplete settings"
printf 'BACKUP_S3_ENDPOINT=https://x.invalid\nBACKUP_S3_BUCKET=b;rm\nBACKUP_S3_ACCESS_KEY_ID=%s\nBACKUP_S3_SECRET_ACCESS_KEY=%s\nBACKUP_AGE_RECIPIENT=%s\n' "$(openssl rand -hex 16)" "$r2_secret" "$age_pub" \
  | run backup-config 2>/dev/null && fail "backup-config accepted a malformed bucket"
printf 'BACKUP_S3_ENDPOINT=https://x.invalid\nBACKUP_S3_BUCKET=paxoficloud-backups\nBACKUP_S3_ACCESS_KEY_ID=%s\nBACKUP_S3_SECRET_ACCESS_KEY=%s\nBACKUP_AGE_RECIPIENT=AGE-SECRET-KEY-1NOTAPUBLICKEY\n' "$(openssl rand -hex 16)" "$r2_secret" \
  | run backup-config 2>/dev/null && fail "backup-config accepted an age secret key"
[ -e "$root/etc/paxoficloud/backup.env" ] && fail "a refused backup update was written"
printf 'BACKUP_S3_ENDPOINT=https://x.invalid\nBACKUP_S3_BUCKET=paxoficloud-backups\nBACKUP_S3_ACCESS_KEY_ID=%s\nBACKUP_S3_SECRET_ACCESS_KEY=%s\nBACKUP_AGE_RECIPIENT=%s\nBACKUP_HEARTBEAT_URL=https://hc-ping.invalid/abcd-1234\n' "$(openssl rand -hex 16)" "$r2_secret" "$age_pub" \
  | run backup-config 2>/dev/null || fail "backup-config refused valid settings"
[ "$(stat -c %a "$root/etc/paxoficloud/backup.env")" = 600 ] || fail "backup.env is not 0600"
grep -qF -- "$r2_secret" "$root/var/log/paxoficloud/deploy.log" && fail "the bucket secret reached the deploy log"
run backup-now 2>/dev/null && fail "backup-now ran without the backup job installed"
run status 2>/dev/null | has '^last backup: none$' || fail "status does not report the last backup"

APP_VERSION="$P" PAXOFICLOUD_ENV_DIR="$root/etc/paxoficloud" COMPOSE_PROFILES=mail \
  docker compose -p paxoficloud -f "$here/../../production/compose.yaml" down -v >/dev/null 2>&1 || true
rm -rf "$root"; root="$staging_root"; export PAXOFICLOUD_ROOT="$root"

echo "OK: deploy agent refuses bad input, releases with each release's own checked compose file (refusing host-level access), rolls back, prunes, goes back once to the previous release when the database allows it, bootstraps the first staff admin without logging the address, wires the mail worker (SMTP) and reports mail status without values, keeps the app on the runtime database user, and on a production host takes the production compose file and drives the write switches, and replaces the encryption keys without losing a stored key"
