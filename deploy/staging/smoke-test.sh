#!/usr/bin/env bash
# Starts the staging runtime (deploy/staging/compose.yaml), or with
# SMOKE_ENV=production the production runtime (deploy/production/compose.yaml),
# from locally built images with throwaway secrets, then checks that it serves
# and that the hardening in docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md holds.
#   APP_VERSION=<tag> [SMOKE_ENV=production] deploy/staging/smoke-test.sh
set -euo pipefail

: "${APP_VERSION:?set APP_VERSION to the image tag to test}"
here="$(cd "$(dirname "$0")" && pwd)"
smoke_env="${SMOKE_ENV:-staging}"
case "$smoke_env" in
  staging)    compose_file="$here/compose.yaml"; admin_host=cloud-staging-admin.paxofi.com ;;
  production) compose_file="$here/../production/compose.yaml"; admin_host=cloud-admin.paxofi.com ;;
  *) echo "SMOKE_ENV must be staging or production" >&2; exit 64 ;;
esac
project=paxoficloud-smoke
env_dir="$(mktemp -d)"
export APP_VERSION PAXOFICLOUD_ENV_DIR="$env_dir"
compose=(docker compose -f "$compose_file" -p "$project")

cleanup() {
  status=$?
  if [ "$status" -ne 0 ]; then "${compose[@]}" ps || true; "${compose[@]}" logs --no-color --tail 50 || true; fi
  "${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$env_dir"
  exit "$status"
}
trap cleanup EXIT

fail() { echo "FAIL: $*" >&2; exit 1; }
# Reads all of stdin before matching, so the writer never gets SIGPIPE when grep -q
# stops at the first match; with pipefail that race failed good checks and could
# hide a forbidden match behind "&& fail".
has() { local input; input="$(cat)"; grep -q "$@" <<<"$input"; }

# Throwaway secrets: random per run, written 0600, never printed.
(
  umask 077
  owner_password="smoke-$(openssl rand -hex 16)"
  app_password="smoke-$(openssl rand -hex 16)"
  redis_password="smoke-$(openssl rand -hex 16)"
  # Two MySQL users, as on the host (identity threat model §6.22).
  printf 'DB_USERNAME=paxoficloud_app\nDB_PASSWORD=%s\nREDIS_PASSWORD=%s\n' "$app_password" "$redis_password" > "$env_dir/app.env"
  printf 'DB_USERNAME=paxoficloud\nDB_PASSWORD=%s\n' "$owner_password" > "$env_dir/owner.env"
  printf 'MYSQL_RANDOM_ROOT_PASSWORD=yes\nMYSQL_DATABASE=paxoficloud\nMYSQL_USER=paxoficloud\nMYSQL_PASSWORD=%s\nMYSQL_APP_PASSWORD=%s\n' "$owner_password" "$app_password" > "$env_dir/mysql.env"
  printf 'REDIS_PASSWORD=%s\n' "$redis_password" > "$env_dir/redis.env"
  # Email outbox key pair and a fake provider token (nothing is ever sent:
  # the queue is empty and the allow-list matches no real address).
  keys="$(docker run --rm --entrypoint php "paxoficloud-php:$APP_VERSION" -r '$k = sodium_crypto_box_keypair(); echo base64_encode(sodium_crypto_box_publickey($k)), " ", base64_encode(sodium_crypto_box_secretkey($k));')"
  printf 'EMAIL_OUTBOX_PUBLIC_KEY=%s\n' "${keys% *}" > "$env_dir/outbox-public.env"
  printf 'EMAIL_OUTBOX_SECRET_KEY=%s\n' "${keys#* }" > "$env_dir/outbox-secret.env"
  printf 'POSTMARK_SERVER_TOKEN=smoke-%s\nRESEND_API_KEY=\nSMTP_HOST=mail.example.invalid\nSMTP_PORT=587\nSMTP_PASSWORD_B64=%s\nEMAIL_RECIPIENT_ALLOWLIST=@example.invalid\n' \
    "$(openssl rand -hex 8)" "$(printf 'smoke-%s' "$(openssl rand -hex 8)" | base64 -w0)" > "$env_dir/mail-providers.env"
  # Cloudflare's documented always-pass test keys (§6.12); never real ones.
  printf 'TURNSTILE_SITE_KEY=1x00000000000000000000AA\nTURNSTILE_SECRET_KEY=1x0000000000000000000000000000000AA\n' > "$env_dir/web.env"
  printf 'MFA_SECRET_KEYS=k1:%s\nMFA_SECRET_ACTIVE_KEY=k1\nMFA_RECOVERY_KEY=%s\n' "$(openssl rand -base64 32)" "$(openssl rand -base64 32)" > "$env_dir/identity-keys.env"
  # Registrant contact key ring (provisioning PV-390): php and the provider worker.
  printf 'CONTACT_DATA_KEYS=k1:%s\nCONTACT_DATA_ACTIVE_KEY=k1\n' "$(openssl rand -base64 32)" > "$env_dir/contact-data-keys.env"
  # Provider connections (PC-1, PC-6): intake key pair and the provider-credential KEK.
  intake="$(docker run --rm --entrypoint php "paxoficloud-php:$APP_VERSION" -r '$k = sodium_crypto_box_keypair(); echo base64_encode(sodium_crypto_box_publickey($k)), " ", base64_encode(sodium_crypto_box_secretkey($k));')"
  printf 'CREDENTIAL_INTAKE_PUBLIC_KEY=%s\n' "${intake% *}" > "$env_dir/credential-intake-public.env"
  printf 'CREDENTIAL_INTAKE_SECRET_KEY=%s\n' "${intake#* }" > "$env_dir/credential-intake-secret.env"
  printf 'PROVIDER_CREDENTIAL_KEYS=k1:%s\nPROVIDER_CREDENTIAL_ACTIVE_KEY=k1\n' "$(openssl rand -base64 32)" > "$env_dir/provider-credential-keys.env"
  # Payments (PY-3): its own intake key pair and key ring.
  payments="$(docker run --rm --entrypoint php "paxoficloud-php:$APP_VERSION" -r '$k = sodium_crypto_box_keypair(); echo base64_encode(sodium_crypto_box_publickey($k)), " ", base64_encode(sodium_crypto_box_secretkey($k));')"
  printf 'PAYMENTS_INTAKE_PUBLIC_KEY=%s\n' "${payments% *}" > "$env_dir/payments-intake-public.env"
  printf 'PAYMENTS_INTAKE_SECRET_KEY=%s\n' "${payments#* }" > "$env_dir/payments-intake-secret.env"
  printf 'PAYMENTS_CREDENTIAL_KEYS=k1:%s\nPAYMENTS_CREDENTIAL_ACTIVE_KEY=k1\n' "$(openssl rand -base64 32)" > "$env_dir/payments-credential-keys.env"
  printf 'PAYMENTS_WEBHOOK_KEYS=k1:%s\nPAYMENTS_WEBHOOK_ACTIVE_KEY=k1\n' "$(openssl rand -base64 32)" > "$env_dir/payments-webhook-keys.env"
)

echo "== start"
# The provider worker connects as the runtime user, which has no grants until
# db:grants below, so it starts only after them (as in the deploy agent's release).
"${compose[@]}" up -d --wait --wait-timeout 240 mysql redis php nginx

echo "== migrate and runtime grants (as the schema owner)"
as_owner() { ( set -a; . "$env_dir/owner.env"; set +a; "${compose[@]}" run --rm -T --no-deps -e DB_USERNAME -e DB_PASSWORD php bin/paxoficloud "$@" ); }
"${compose[@]}" exec -T php bin/paxoficloud migrate 2>/dev/null && fail "the runtime user could run migrations"
as_owner migrate
as_owner migrate:status
as_owner db:grants paxoficloud_app
"${compose[@]}" up -d --wait --wait-timeout 120

echo "== runtime user is append-only on the audit log (§6.22)"
php_env="$("${compose[@]}" exec -T php env)"
grep -qx 'DB_USERNAME=paxoficloud_app' <<<"$php_env" || fail "php does not connect as the runtime user"
runtime_sql() { "${compose[@]}" exec -T -e "MYSQL_PWD=$(sed -n 's/^MYSQL_APP_PASSWORD=//p' "$env_dir/mysql.env")" mysql mysql -u paxoficloud_app paxoficloud -e "$1" 2>&1; }
runtime_sql 'SELECT COUNT(*) FROM audit_events' >/dev/null || fail "runtime user cannot read the audit log"
# Captured first: grep -q in a pipe would close it early and trip pipefail.
for statement in 'DELETE FROM audit_events' "UPDATE audit_events SET outcome = 'failure'" 'SELECT * FROM schema_migrations' 'CREATE TABLE smoke_ddl (id INT)'; do
  out="$(runtime_sql "$statement" || true)"
  grep -q 'ERROR 1142' <<<"$out" || fail "runtime user was allowed: $statement"
done
owner_secret="$(sed -n 's/^DB_PASSWORD=//p' "$env_dir/owner.env")"
for service in php nginx redis; do
  service_env="$("${compose[@]}" exec -T "$service" env)"
  grep -qF -- "$owner_secret" <<<"$service_env" && fail "the schema owner password is present in $service"
done

echo "== serve"
base=http://127.0.0.1:8080
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/health/live")" = 200 || fail "/health/live is not 200"
test "$(curl -s "$base/health/ready")" = '{"status":"healthy"}' || fail "/health/ready is not healthy"
headers="$(curl -s -D - -o /dev/null "$base/health/live" | tr -d '\r')"
grep -qi '^content-security-policy:' <<<"$headers" || fail "CSP header missing"
grep -qi '^x-powered-by:' <<<"$headers" && fail "X-Powered-By leaked"
grep -qiE '^server: nginx/[0-9]' <<<"$headers" && fail "nginx version leaked"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/.env")" = 404 || fail "dotfile not blocked"
sectxt=$(curl -sf -D - -o /dev/null "$base/.well-known/security.txt") || fail "security.txt missing (PW-9)"
grep -qi '^content-type: text/plain' <<<"$sectxt" || fail "security.txt not served as text (PW-9)"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/.well-known/other.txt")" = 404 || fail "a dot path other than security.txt is served"

echo "== only the tunnel may name the visitor (ST-03)"
"${compose[@]}" exec -T nginx cat /var/run/trusted-proxy.conf
[ "$("${compose[@]}" exec -T nginx grep -c '^set_real_ip_from ' /var/run/trusted-proxy.conf | tr -d '\r')" = 2 ] || fail "Nginx trusts more than loopback and the gateway"
"${compose[@]}" exec -T nginx nginx -T 2>/dev/null | has 'set_real_ip_from .*/' && fail "Nginx trusts a whole address range"
curl -s -o /dev/null -H 'CF-Connecting-IP: 203.0.113.7' "$base/health/live?from=tunnel"
"${compose[@]}" exec -T php php -r '$c = fsockopen("nginx", 8080); fwrite($c, "GET /health/live?from=container HTTP/1.1\r\nHost: nginx\r\nCF-Connecting-IP: 203.0.113.8\r\nConnection: close\r\n\r\n"); exit(str_contains((string) stream_get_contents($c), " 200 ") ? 0 : 1);' || fail "another container could not reach Nginx"
access="$("${compose[@]}" logs --no-log-prefix nginx 2>&1)"
grep -q '^203\.0\.113\.7 .*from=tunnel' <<<"$access" || fail "the visitor's address from the tunnel was not used"
grep -q 'from=container' <<<"$access" || fail "the request from another container was not logged"
grep -q '^203\.0\.113\.8 ' <<<"$access" && fail "another container could name the visitor"

echo "== web app"
logo="$(curl -sf -D - -o /dev/null "$base/email/logo-mark.png" | tr -d '\r')" || fail "email logo missing (E-20)"
has -i '^content-type: image/png' <<< "$logo" || fail "email logo is not a PNG"
has -i '^cross-origin-resource-policy: cross-origin' <<< "$logo" || fail "mail programs cannot load the email logo"
web="$(curl -s -D - "$base/" | tr -d '\r')"
grep -q '^HTTP/1.1 200' <<<"$web" || fail "/ is not 200"
grep -q '<div id="root"></div>' <<<"$web" || fail "/ does not serve the web app"
# Same-origin code only, plus Cloudflare Turnstile's script and iframe (identity threat model §6.12).
grep -qi "^content-security-policy: default-src 'self'; script-src 'self' https://challenges.cloudflare.com; frame-src https://challenges.cloudflare.com;" <<<"$web" || fail "web CSP missing"
grep -qi '^x-frame-options: DENY' <<<"$web" || fail "web X-Frame-Options missing"
grep -qi '^cache-control: no-cache' <<<"$web" || fail "index.html must not be cached"
grep -q '<script>' <<<"$web" && fail "inline script in index.html breaks the CSP"
echo "== pages for search engines (PW-12)"
for path in search prices register legal/terms legal/privacy; do
  curl -s "$base/$path" | has "rel=\"canonical\" href=\"https://cloud.paxofi.com/$path\"" || fail "/$path has no address of its own"
done
curl -s "$base/sitemap.xml" | has '<loc>https://cloud.paxofi.com/prices</loc>' || fail "sitemap.xml missing"
curl -s "$base/admin" | has 'rel="canonical" href="https://cloud.paxofi.com/"' || fail "/admin does not serve the customer app"
asset="$(grep -oE '/assets/index-[A-Za-z0-9_-]+\.js' <<<"$web" | head -1)"
test -n "$asset" || fail "no script asset referenced"
curl -s -D - -o /dev/null "$base$asset" | tr -d '\r' | has -i '^cache-control: public, max-age=31536000, immutable' || fail "hashed assets not cached"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/assets/missing.js")" = 404 || fail "missing asset must 404"
curl -s "$base/dashboard" | has '<div id="root"></div>' || fail "SPA fallback missing"
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$base/")" = 403 || fail "web app accepts POST"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/api/nope")" = 404 || fail "/api is not routed to PHP"
curl -s "$base/api/nope" | has '"code":"route_not_found"' || fail "/api 404 is not the API's problem+json"
test "$(head -c 2000000 /dev/zero | curl -s -o /dev/null -w '%{http_code}' --data-binary @- "$base/health/live")" = 413 || fail "body size limit not enforced"
echo "== admin host"
# §6.18/§6.19: the staff console and /admin-api answer only on the admin host.
admin=(-H "Host: $admin_host")
admin_page="$(curl -s -D - "${admin[@]}" "$base/enrol" | tr -d '\r')"
grep -q '^HTTP/1.1 200' <<<"$admin_page" || fail "admin host does not serve the console"
grep -q '<title>PaxofiCloud Staff</title>' <<<"$admin_page" || fail "admin host does not serve admin.html"
grep -qi '^content-security-policy: .*frame-ancestors' <<<"$admin_page" || fail "admin console lacks CSP"
grep -qi '^content-security-policy: .*challenges.cloudflare.com' <<<"$admin_page" && fail "admin CSP allows third-party script"
grep -qi '^permissions-policy: .*publickey-credentials-get=(self)' <<<"$admin_page" || fail "admin Permissions-Policy missing"
test "$(curl -s -o /dev/null -w '%{http_code}' "${admin[@]}" "$base/admin-api/v1/auth/session")" = 401 || fail "admin API not reachable on the admin host"
test "$(curl -s -o /dev/null -w '%{http_code}' "${admin[@]}" "$base/api/v1/auth/session")" = 404 || fail "customer API served on the admin host"
test "$(curl -s -o /dev/null -w '%{http_code}' "${admin[@]}" "$base/index.html")" = 404 || fail "customer portal served on the admin host"
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' "${admin[@]}" --data '{}' "$base/admin-api/v1/auth/passkey/options")" = 403 || fail "admin write accepted without Origin"
curl -s -X POST -H 'Content-Type: application/json' -H "Origin: https://$admin_host" "${admin[@]}" --data '{}' "$base/admin-api/v1/auth/passkey/options" \
  | has "\"rpId\":\"$admin_host\"" || fail "passkey sign-in options not issued"
# §6.20: code sign-in is wired (MFA keys, Argon2id, Redis): an unknown address gets the uniform 401, not 503.
curl -s -X POST -H 'Content-Type: application/json' -H "Origin: https://$admin_host" "${admin[@]}" --data '{"email":"nobody@example.test","password":"not a real password at all"}' "$base/admin-api/v1/auth/password" \
  | has '"code":"sign_in_failed"' || fail "staff password sign-in not wired"
curl -s -X POST -H 'Content-Type: application/json' -H "Origin: https://$admin_host" "${admin[@]}" --data '{"token":"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"}' "$base/admin-api/v1/enrolment/start" \
  | has '"code":"invitation_invalid"' || fail "staff sign-in setup not wired"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/admin-api/v1/auth/session")" = 404 || fail "admin API reachable on the customer host"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/admin.html")" = 404 || fail "admin console served on the customer host"
curl -s "$base/" | has '<title>Domain names and web hosting in Nigeria | PaxofiCloud</title>' || fail "customer host does not serve the portal"
"${compose[@]}" exec -T php php -r 'exit(ini_get("expose_php") || ini_get("opcache.validate_timestamps") ? 1 : 0);' || fail "production php.ini not applied"
"${compose[@]}" exec -T php php -r 'exit(extension_loaded("bcmath") && extension_loaded("sodium") && extension_loaded("xmlreader") ? 0 : 1);' || fail "required PHP extensions missing"

echo "== mail worker"
# The worker boots with its keys and provider config and drains an empty queue.
"${compose[@]}" run --rm -T mail-worker php bin/paxoficloud mail:work --once | has 'Processed 0 email(s).' || fail "mail worker does not start"
# M-02/E-6: the web tier holds the outbox PUBLIC key only, never provider tokens or the secret key.
web_env="$("${compose[@]}" exec -T php env)"
grep -q '^EMAIL_OUTBOX_PUBLIC_KEY=.' <<<"$web_env" || fail "web tier lacks the outbox public key"
grep -qE '^(EMAIL_OUTBOX_SECRET_KEY|POSTMARK_SERVER_TOKEN|RESEND_API_KEY|BREVO_[A-Z_]+|SMTP_[A-Z_]+)=' <<<"$web_env" && fail "email secrets present in the php container"
# §6.12: the Turnstile secret reaches the web tier and nothing else.
grep -q '^TURNSTILE_SECRET_KEY=.' <<<"$web_env" || fail "web tier lacks the Turnstile secret"
grep -q '^MFA_RECOVERY_KEY=.' <<<"$web_env" || fail "web tier lacks the MFA keys"
"${compose[@]}" run --rm -T mail-worker env | has -E '^(TURNSTILE_|MFA_)' && fail "web tier keys present in the mail worker"

echo "== provider worker"
# PC-1/PC-6: it boots with the intake secret key and the KEK, and drains an empty intake.
# A fresh container: the long-running one may still be backing off from starting before the grants.
"${compose[@]}" run --rm -T provider-worker php bin/paxoficloud providers:work --once | has 'Handled 0 credential submission(s).' || fail "provider worker does not start"
grep -q '^CREDENTIAL_INTAKE_PUBLIC_KEY=.' <<<"$web_env" || fail "web tier lacks the credential intake public key"
grep -qE '^(CREDENTIAL_INTAKE_SECRET_KEY|PROVIDER_CREDENTIAL_[A-Z_]+)=' <<<"$web_env" && fail "credential intake secret key or KEK present in the php container"
"${compose[@]}" run --rm -T mail-worker env | has -E '^(CREDENTIAL_INTAKE_SECRET_KEY|PROVIDER_CREDENTIAL_[A-Z_]+)=' && fail "credential keys present in the mail worker"
provider_env="$("${compose[@]}" run --rm -T provider-worker env)"
grep -qE '^(TURNSTILE_|MFA_|EMAIL_OUTBOX_SECRET_KEY|SMTP_|POSTMARK_)' <<<"$provider_env" && fail "web or mail secrets present in the provider worker"
test "$(curl -s -o /dev/null -w '%{http_code}' "${admin[@]}" "$base/admin-api/v1/provider-connections")" = 401 || fail "provider connections reachable without a staff session"
grep -qE '^PAYMENTS_' <<<"$provider_env" && fail "payments keys present in the provider worker"

echo "== payments worker"
# PY-3: it boots with the payments intake secret key and key ring, and drains an empty payments lane.
"${compose[@]}" run --rm -T payments-worker php bin/paxoficloud payments:work --once | has 'Handled 0 gateway credential submission(s).' || fail "payments worker does not start"
grep -q '^PAYMENTS_INTAKE_PUBLIC_KEY=.' <<<"$web_env" || fail "web tier lacks the payments intake public key"
grep -qE '^(PAYMENTS_INTAKE_SECRET_KEY|PAYMENTS_CREDENTIAL_[A-Z_]+|PAYMENTS_WEBHOOK_[A-Z_]+)=' <<<"$web_env" && fail "payments intake secret key or key ring present in the php container"
# Captured first: under pipefail an early `grep -q` exit could hide a match.
mail_env="$("${compose[@]}" run --rm -T mail-worker env)"
grep -qE '^PAYMENTS_' <<<"$mail_env" && fail "payments keys present in the mail worker"
payments_env="$("${compose[@]}" run --rm -T payments-worker env)"
grep -qE '^(CREDENTIAL_INTAKE_SECRET_KEY|PROVIDER_CREDENTIAL_|TURNSTILE_|MFA_|EMAIL_OUTBOX_SECRET_KEY|SMTP_|POSTMARK_)' <<<"$payments_env" && fail "provider, web or mail secrets present in the payments worker"

echo "== payments web"
# PY-7: exactly two webhook paths, POST only, answered by payments-web; the signature is checked before anything else.
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "$base/webhooks/paystack")" = 401 || fail "unsigned Paystack webhook not refused"
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "$base/webhooks/flutterwave")" = 401 || fail "unsigned Flutterwave webhook not refused"
# Signed, but no webhook secret is stored in this throwaway database: 503, so the gateway retries (key ring and DB are wired).
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Paystack-Signature: t=1,v1=k:00' --data '{}' "$base/webhooks/paystack")" = 503 || fail "payments-web does not answer 503 without a webhook secret"
# RK-6: the old header is no signature at all.
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'x-paystack-signature: 00' --data '{}' "$base/webhooks/paystack")" = 401 || fail "the old Paystack header is accepted"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/webhooks/paystack")" = 403 || fail "webhook path accepts GET"
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST --data '{}' "$base/webhooks/stripe")" = 404 || fail "an unknown webhook path is routed"
test "$(head -c 70000 /dev/zero | curl -s -o /dev/null -w '%{http_code}' --data-binary @- "$base/webhooks/paystack")" = 413 || fail "webhook body limit not enforced"
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST --data '{}' "${admin[@]}" "$base/webhooks/paystack")" = 403 || fail "webhooks served on the admin host"
# Email delivery reports (email E-15): no webhook secret here, so the receivers do not exist.
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST --data '{}' "$base/webhooks/email/brevo")" = 404 || fail "an unconfigured email webhook answered"
test "$(curl -s -o /dev/null -w '%{http_code}' "$base/webhooks/email/postmark")" = 403 || fail "email webhook path accepts GET"
test "$(head -c 70000 /dev/zero | curl -s -o /dev/null -w '%{http_code}' --data-binary @- "$base/webhooks/email/resend")" = 413 || fail "email webhook body limit not enforced"
test "$(curl -s -o /dev/null -w '%{http_code}' -X POST --data '{}' "$base/webhooks/email/sendgrid")" = 404 || fail "an unknown email webhook path is routed"
payments_web_env="$("${compose[@]}" exec -T payments-web env)"
grep -q '^APP_ROLE=payments-web$' <<<"$payments_web_env" || fail "payments-web role not set"
grep -q '^PAYMENTS_WEBHOOK_KEYS=.' <<<"$payments_web_env" || fail "payments-web lacks the webhook key ring"
grep -qE '^(PAYMENTS_CREDENTIAL_|PAYMENTS_INTAKE_|CREDENTIAL_INTAKE_|PROVIDER_CREDENTIAL_|TURNSTILE_|MFA_|EMAIL_OUTBOX_|SMTP_|POSTMARK_)' <<<"$payments_web_env" && fail "payments-web holds secrets it does not need"
grep -q '^APP_ROLE=' <<<"$web_env" && fail "the web tier runs with a role"

echo "== hardening"
for service in php nginx redis provider-worker payments-worker payments-web; do
  id="$("${compose[@]}" ps -q "$service")"
  test "$(docker inspect -f '{{.HostConfig.ReadonlyRootfs}}' "$id")" = true || fail "$service root filesystem is writable"
  docker inspect -f '{{json .HostConfig.SecurityOpt}}' "$id" | has 'no-new-privileges:true' || fail "$service lacks no-new-privileges"
done
test "$("${compose[@]}" exec -T php id -u)" != 0 || fail "php runs as root"
test "$("${compose[@]}" exec -T redis id -u)" != 0 || fail "redis runs as root"
# D-07: the web tier never holds the provider-credential KEK.
"${compose[@]}" exec -T php env | has '^PROVIDER_CREDENTIAL' && fail "KEK present in the php container"
# PV-390: the contact key ring is for the web tier and the provider worker only.
for service in php provider-worker; do
  "${compose[@]}" exec -T "$service" env | has '^CONTACT_DATA_KEYS=.' || fail "$service lacks the contact data key ring"
done
for service in nginx redis payments-worker payments-web; do
  "${compose[@]}" exec -T "$service" env | has '^CONTACT_DATA_' && fail "$service holds the contact data key ring"
done
# P-5/D-04: secret values live only in env files. They must never appear in a
# container's command, entrypoint or labels (visible to `docker inspect`).
for service in php nginx mysql redis provider-worker payments-worker payments-web; do
  id="$("${compose[@]}" ps -q "$service")"
  config="$(docker inspect -f '{{json .Config.Cmd}}{{json .Config.Entrypoint}}{{json .Config.Labels}}' "$id")"
  test -n "$config" || fail "cannot inspect $service"
  while IFS='=' read -r _ value; do
    [ -n "$value" ] || continue
    grep -qF -- "$value" <<<"$config" && fail "a secret value appears in the $service container definition"
  done < <(grep -hE "^(DB|MYSQL|REDIS)_PASSWORD=|^EMAIL_OUTBOX_SECRET_KEY=|^POSTMARK_SERVER_TOKEN=|^SMTP_PASSWORD_B64=|^TURNSTILE_SECRET_KEY=|^MFA_(SECRET_KEYS|RECOVERY_KEY)=|^CONTACT_DATA_KEYS=|^CREDENTIAL_INTAKE_SECRET_KEY=|^PROVIDER_CREDENTIAL_KEYS=|^PAYMENTS_INTAKE_SECRET_KEY=|^PAYMENTS_CREDENTIAL_KEYS=|^PAYMENTS_WEBHOOK_KEYS=" "$env_dir"/*.env)
done
# Code inside the image is not writable by the PHP user.
"${compose[@]}" exec -T php sh -c 'test ! -w /app/src && test ! -w /app/vendor' || fail "application code is writable"
# Only Nginx is published, and only on loopback.
published="$(docker ps --filter "label=com.docker.compose.project=$project" --format '{{.Ports}}' | grep -o '[0-9.:]*->' || true)"
test "$published" = "127.0.0.1:8080->" || fail "unexpected published ports: $published"

if [ "$smoke_env" = production ]; then
  echo "== production only"
  # The runtime really is production: live gateways, no registrar sandboxes, no mail allow-list.
  grep -qx 'APP_ENV=production' <<<"$web_env" || fail "php does not run with APP_ENV=production"
  # DP-4: the resolved-configuration cache (database password included) is
  # written only to a per-container tmpfs owned by www-data, never to the
  # image or the host disk.
  for service in php provider-worker payments-worker payments-web; do
    id="$("${compose[@]}" ps -q "$service")"
    docker inspect -f '{{json .HostConfig.Tmpfs}}' "$id" | has '"/app/storage/cache":"uid=33,gid=33,mode=0700,size=4m"' \
      || fail "$service has no tmpfs for the configuration cache"
  done
  "${compose[@]}" exec -T php sh -c 'test -w /app/storage/cache && test "$(stat -c %a /app/storage/cache)" = 700' \
    || fail "the configuration cache directory is not private to www-data"
  "${compose[@]}" exec -T php sh -c 'ls -A /app/storage/cache | grep -q .' || fail "PCF wrote no configuration cache in production"
  "${compose[@]}" exec -T php sh -c 'grep -qs "$(printf %s "$DB_PASSWORD")" /proc/mounts' && fail "a secret appears in the mount table"
  # The write switches are absent, so registrations and DNS writes stay off (DR-4, ADR-003).
  provider_env="$("${compose[@]}" exec -T provider-worker env)"
  grep -qE '^(REGISTRAR_WRITES|DNS_WRITES|HOSTING_WRITES|HOSTING_DELETIONS)=' <<<"$provider_env" && fail "a write switch is on without its file"
  printf 'REGISTRAR_WRITES=enabled\n' > "$env_dir/registrar-writes.env"
  "${compose[@]}" up -d --no-deps --force-recreate --wait --wait-timeout 120 provider-worker >/dev/null
  "${compose[@]}" exec -T provider-worker env | has -x 'REGISTRAR_WRITES=enabled' || fail "the provider worker did not read the registrar switch"
  "${compose[@]}" exec -T php env | has '^REGISTRAR_WRITES=' && fail "the registrar switch reached the web tier"
  "${compose[@]}" exec -T payments-worker env | has '^REGISTRAR_WRITES=' && fail "the registrar switch reached the payments worker"
  rm -f "$env_dir/registrar-writes.env"
fi

# SEC-010 (Domains-first Launch Plan A9): with ZAP_SCAN=1, as in CI, run the
# OWASP ZAP baseline against the running stack before it is torn down.
if [ "${ZAP_SCAN:-0}" = 1 ]; then
  "$here/zap-scan.sh" "$base/" "${ZAP_REPORT_DIR:-$env_dir/zap-report}" || fail "ZAP baseline found High risk alerts"
fi

echo "OK: $smoke_env runtime $APP_VERSION serves and is hardened"
