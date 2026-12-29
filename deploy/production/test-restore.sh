#!/usr/bin/env bash
# Loses a production server and brings it back (deploy threat model §13), with
# real images, the real backup script and the real deploy agent. Only the
# upload is a stand-in: it keeps the encrypted file in a folder.
#   BASE_TAG=<tag of locally built paxoficloud-php/nginx images> deploy/production/test-restore.sh
# Needs age. Uses the project name and port of the agent, so run it alone.
set -euo pipefail

: "${BASE_TAG:?set BASE_TAG to the tag of the locally built images}"
here="$(cd "$(dirname "$0")" && pwd)"
agent="$here/../staging/host/paxoficloud-deploy"
box="$(mktemp -d)"
A=$(printf 'a%.0s' {1..40}); N=$(printf 'b%.0s' {1..40})
fail() { echo "FAIL: $*" >&2; exit 1; }
has() { local input; input="$(cat)"; grep -q "$@" <<<"$input"; }
run() { SSH_ORIGINAL_COMMAND="$1" "$agent"; }
log() { cat "$PAXOFICLOUD_ROOT/var/log/paxoficloud/deploy.log"; }
health() { curl -s --max-time 3 http://127.0.0.1:8080/health/ready || true; }
running() { docker ps --filter "name=paxoficloud-$1-1" --format '{{.Names}}'; }
in_service() { docker exec -i "$(running "$1")" php bin/paxoficloud "${@:2}"; }
new_host() {
  PAXOFICLOUD_ROOT="$box/$1"; export PAXOFICLOUD_ROOT
  mkdir -p "$PAXOFICLOUD_ROOT/etc/paxoficloud-deploy"
  echo "${2:-production}" > "$PAXOFICLOUD_ROOT/etc/paxoficloud-deploy/environment"
}
env_dir() { echo "$PAXOFICLOUD_ROOT/etc/paxoficloud"; }
lose_server() {
  APP_VERSION="$A" PAXOFICLOUD_ENV_DIR="$box/none" COMPOSE_PROFILES=mail \
    docker compose -p paxoficloud -f "$here/compose.yaml" down -v --remove-orphans >/dev/null 2>&1 || true
}
cleanup() {
  status=$?
  [ "$status" -ne 0 ] && tail -40 "${PAXOFICLOUD_ROOT:-/none}/var/log/paxoficloud/deploy.log" 2>/dev/null
  lose_server
  # The agent prunes image tags it does not keep; the next test needs this one.
  for repo in paxoficloud-php paxoficloud-nginx; do docker tag "restore-test/$repo:base" "$repo:$BASE_TAG" 2>/dev/null || true; done
  rm -rf "${box:?}"
  exit "$status"
}
trap cleanup EXIT
# `down` needs every env file the compose file names to exist.
mkdir -p "$box/none"
for f in $(grep -oE '/[a-z0-9-]{1,40}\.env"' "$here/compose.yaml" | tr -d '/"' | sort -u); do : > "$box/none/$f"; done

for repo in paxoficloud-php paxoficloud-nginx; do docker tag "$repo:$BASE_TAG" "restore-test/$repo:base"; docker tag "$repo:$BASE_TAG" "$repo:$A"; done
# N is a newer release: it has one more table.
printf 'FROM restore-test/paxoficloud-php:base\nUSER root\nRUN %s\nUSER www-data\n' \
  "sed -i \"s/^        'accounts' => self::CRUD,/        'accounts' => self::CRUD, 'agent_test_one' => self::CRUD,/\" src/Infrastructure/Database/RuntimeGrants.php && grep -q agent_test_one src/Infrastructure/Database/RuntimeGrants.php && printf 'CREATE TABLE agent_test_one (id INT NOT NULL PRIMARY KEY);' > migrations/9001_agent_test_one.sql" \
  | docker build -q -t "paxoficloud-php:$N" - >/dev/null
docker tag "paxoficloud-php:$N" restore-test/paxoficloud-php:newer
load_images() {
  docker tag restore-test/paxoficloud-php:base "paxoficloud-php:$A"; docker tag restore-test/paxoficloud-nginx:base "paxoficloud-nginx:$A"
  docker tag restore-test/paxoficloud-php:newer "paxoficloud-php:$N"; docker tag restore-test/paxoficloud-nginx:base "paxoficloud-nginx:$N"
}
web_secrets() { printf 'TURNSTILE_SITE_KEY=1x00000000000000000000AA\nTURNSTILE_SECRET_KEY=1x0000000000000000000000000000000AA\n' | run web-secrets 2>/dev/null || fail "web-secrets failed"; }
mail_secrets() { printf 'SMTP_HOST=mail.example.invalid\nSMTP_PORT=465\nSMTP_USERNAME=no-reply@example.invalid\nSMTP_PASSWORD=%s\nEMAIL_PROVIDER=smtp\n' "$(openssl rand -hex 12)" | run mail-secrets 2>/dev/null || fail "mail-secrets failed"; }

echo "== a production server with a customer, a staff member and a stored key"
load_images; new_host old
if run "restore-finish" 2>/dev/null; then fail "restore-finish ran without a restore"; fi
web_secrets; mail_secrets
run "release $A" 2>/dev/null || fail "release A failed"
printf 'EMAIL=first-admin@example.invalid\nNAME=Ada Lovelace\n' | run staff-bootstrap 2>/dev/null || fail "staff-bootstrap failed"
printf 'restore-test-token-0123456789\n' | in_service provider-worker credentials:set hetzner-prod hetzner prod read-write "$(date -u -d '+200 days' +%F)" >/dev/null || fail "test setup: no credential stored"
query() { docker exec -i "$(running mysql)" sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -N --default-character-set=utf8mb4 -u "$MYSQL_USER" "$MYSQL_DATABASE"'; }
query <<<"INSERT INTO accounts (id, type, name) VALUES (REPEAT('d', 32), 'personal', 'Adébáyọ̀ O\\'Neil');"
for name in registrar-writes hosting-writes hosting-deletions; do run "switch $name on" 2>/dev/null || fail "switch $name on failed"; done
audit_rows="$(query <<<'SELECT COUNT(*) FROM audit_events')"
[ "$audit_rows" -gt 0 ] || fail "test setup: no audit entry"

echo "== its hourly backup"
identity="$box/identity.txt"
age-keygen -o "$identity" 2>/dev/null
mkdir "$box/bin" "$box/bucket"
cat > "$box/bin/curl" <<'STUB'
#!/usr/bin/env bash
cat >/dev/null
while [ $# -gt 0 ]; do [ "$1" = -T ] && cp "$2" "$BUCKET/$(date -u +%s%N).pxbk"; shift; done
STUB
chmod +x "$box/bin/curl"
printf 'BACKUP_S3_ENDPOINT=https://x.invalid\nBACKUP_S3_BUCKET=paxoficloud-backups\nBACKUP_S3_ACCESS_KEY_ID=%s\nBACKUP_S3_SECRET_ACCESS_KEY=%s\nBACKUP_AGE_RECIPIENT=%s\n' \
  "$(openssl rand -hex 16)" "$(openssl rand -hex 32)" "$(age-keygen -y "$identity")" | run backup-config 2>/dev/null || fail "backup-config failed"
BUCKET="$box/bucket" PATH="$box/bin:$PATH" "$here/host/paxoficloud-backup" 2>/dev/null || fail "the backup failed"
backup="$(find "$box/bucket" -name '*.pxbk' | head -n 1)"
[ -s "$backup" ] || fail "no backup was uploaded"
stamp="$(sed -nE 's/^ok ([0-9TZ]+) .*/\1/p' "$PAXOFICLOUD_ROOT/var/lib/paxoficloud/backup-last")"
open_backup() { age -d -i "$identity" "$backup"; }

echo "== refused on a server that has a release, or has data without one"
containers="$(docker ps -q --no-trunc | sort)"
open_backup | run "restore $A" 2>/dev/null && fail "restored over a running release"
new_host second
open_backup | run "restore $A" 2>/dev/null && fail "restored although a database volume exists"
log | has 'already holds a database or containers; nothing changed' || fail "the existing database was not named as the reason"
[ "$(docker ps -q --no-trunc | sort)" = "$containers" ] || fail "a refused restore touched a container"

echo "== the server is lost"
lose_server
[ -z "$(docker volume ls -q --filter name=^paxoficloud_)" ] || fail "test setup: a volume is left"

echo "== the drill passes for the same file, also with a newer release"
load_images
"$here/restore-test.sh" "$backup" "$identity" "paxoficloud-php:$N" "hourly/$stamp.pxbk" >"$box/drill.txt" 2>&1 || { cat "$box/drill.txt" >&2; fail "the drill failed"; }
grep -q 'applying the newer migrations' "$box/drill.txt" || fail "the drill did not see that the backup is older"
"$here/restore-test.sh" "$backup" "$identity" "paxoficloud-php:$N" daily/20200101.pxbk >/dev/null 2>&1 && fail "the drill accepted a backup under another day's name"

echo "== refused input changes nothing"
new_host staging staging
open_backup | run "restore $A" 2>/dev/null && fail "restore ran on staging"
run restore-finish 2>/dev/null && fail "restore-finish ran on staging"
new_host new
mkdir "$box/parts" "$box/keys"
open_backup | tar -C "$box/parts" -xf -
tar -C "$box/keys" -xzf "$box/parts/secrets.tar.gz"
# Packs parts and keys again with right checksums, so only the change under test is wrong.
pack() {
  tar -C "$box/keys" -czf "$box/parts/secrets.tar.gz" .
  { head -n 3 "$box/parts/manifest.txt"; (cd "$box/parts" && sha256sum database.sql.gz secrets.tar.gz); } > "$box/m"; mv "$box/m" "$box/parts/manifest.txt"
  tar -C "$box/parts" -cf - manifest.txt database.sql.gz secrets.tar.gz
}
refused() {
  local why="$1"
  if run "restore $A" 2>"$box/out"; then fail "accepted: $why"; fi
  grep -q 'nothing changed' "$box/out" || { cat "$box/out" >&2; fail "refused without saying that nothing changed: $why"; }
  [ -z "$(docker volume ls -q --filter name=^paxoficloud_)" ] && [ ! -e "$(env_dir)/app.env" ] && [ ! -e "$PAXOFICLOUD_ROOT/var/lib/paxoficloud/restore-hold" ] || fail "a refused restore left something: $why"
  [ -z "$(find "$PAXOFICLOUD_ROOT/var/lib/paxoficloud" -name '.restore.*')" ] || fail "decrypted files were left: $why"
}
echo nonsense | refused "nonsense"
refused "nothing at all" </dev/null
{ printf x; open_backup; } | refused "a damaged file"
tar -C "$box/parts" -cf - manifest.txt database.sql.gz | refused "a missing part"
cp "$box/parts/database.sql.gz" "$box/db"; printf 'x' >> "$box/parts/database.sql.gz"
tar -C "$box/parts" -cf - manifest.txt database.sql.gz secrets.tar.gz | refused "a changed checksum"
cp "$box/db" "$box/parts/database.sql.gz"
echo x > "$box/keys/other.env"; pack | refused "an unknown key file"; rm "$box/keys/other.env"
ln -s /etc/passwd "$box/keys/redis2.env"; pack | refused "a link"; rm "$box/keys/redis2.env"
cp "$box/keys/owner.env" "$box/owner"
echo 'DB_PASSWORD=$(touch /tmp/owned)' >> "$box/keys/owner.env"; pack | refused "a shell command in owner.env"
{ cat "$box/owner"; echo 'PATH=/tmp'; } > "$box/keys/owner.env"; pack | refused "another setting in owner.env"
rm "$box/keys/owner.env"; pack | refused "no owner.env"; cp "$box/owner" "$box/keys/owner.env"
open_backup | run "restore $(printf 'c%.0s' {1..40})" 2>/dev/null && fail "restored with images that are not loaded"

echo "== a database that does not load leaves the server empty, so it can be tried again"
{ gzip -dc "$box/db" | sed -n '1,60p'; echo 'THIS IS NOT SQL;'; echo '-- Dump completed'; } | gzip > "$box/parts/database.sql.gz"
# WK-6: a backup from before the webhook ring is not refused for lacking it; this one gets as far as its broken database.
rm "$box/keys/payments-webhook-keys.env"
pack | run "restore $A" 2>"$box/out" && fail "a broken database was accepted"
grep -q 'the host is empty again' "$box/out" || { cat "$box/out" >&2; fail "the half-loaded database was not cleared"; }
[ -z "$(docker volume ls -q --filter name=^paxoficloud_)" ] && [ ! -e "$(env_dir)/app.env" ] && [ ! -e "$PAXOFICLOUD_ROOT/var/lib/paxoficloud/restore-hold" ] || fail "a failed restore left something behind"

echo "== the backup loads into the new server with a newer release"
load_images
started="$(date +%s)"
open_backup | run "restore $N" 2>"$box/out" || { cat "$box/out" >&2; fail "the restore failed"; }
open_backup | run "restore $N" 2>/dev/null && fail "a second restore was accepted"
[ "$(run status 2>/dev/null | grep -c "^restored: backup=$stamp release=$A")" = 1 ] || fail "status does not name the loaded backup"
[ -e "$(env_dir)/backup.env" ] && fail "the old backup settings came back"
for f in registrar-writes hosting-writes hosting-deletions dns-writes; do [ -e "$(env_dir)/$f.env" ] && fail "the $f switch came back on"; done
for f in "$box"/old/etc/paxoficloud/*.env; do
  name="$(basename "$f")"
  case "$name" in mail-providers.env|web.env|backup.env|*-writes.env|hosting-deletions.env) continue ;; esac
  cmp -s "$f" "$(env_dir)/$name" || fail "$name is not the old server's"
  [ "$(stat -c %a "$(env_dir)/$name")" = 600 ] || fail "$name is not 0600"
done
web_secrets; mail_secrets
run "release $N" 2>/dev/null || fail "the release after the restore failed"
echo "loaded and serving after $(( $(date +%s) - started )) seconds"
[ "$(health)" = '{"status":"healthy"}' ] || fail "the restored site is not healthy"
[ "$(query <<<"SELECT name FROM accounts WHERE id = REPEAT('d', 32)")" = "Adébáyọ̀ O'Neil" ] || fail "the customer is not back, or their name changed"
[ "$(query <<<'SELECT COUNT(*) FROM audit_events')" -ge "$audit_rows" ] || fail "audit entries are missing"
in_service php audit:verify >/dev/null || fail "the audit chain is broken after the restore"
in_service php ledger:verify >/dev/null || fail "the ledger is wrong after the restore"
run "rotate-keys provider" 2>/dev/null || fail "the stored provider key does not open after the restore"

echo "== nothing real starts by itself"
run status 2>/dev/null | has -x 'registrar-writes=off dns-writes=off hosting-writes=off hosting-deletions=off' || fail "a switch is on after the restore"
[ -n "$(running provider-worker)" ] || fail "the provider worker did not start"
waits() { [ -z "$(running payments-worker)" ] && [ -z "$(running mail-worker)" ]; }
waits || fail "the mail or payments worker started by itself"
run "rotate-keys payments" 2>/dev/null && fail "a key rotation started the payments worker"
run "release $N" 2>/dev/null || fail "a second release failed"
waits || fail "a later release started a waiting worker"
run restore-finish 2>/dev/null || fail "restore-finish failed"
[ -n "$(running payments-worker)" ] && [ -n "$(running mail-worker)" ] || fail "the waiting workers did not start"
run restore-finish 2>/dev/null && fail "restore-finish ran twice"
run status 2>/dev/null | has '^restored: ' && fail "status still says that the workers wait"
for f in "$(env_dir)"/{app,owner,identity-keys,payments-credential-keys}.env; do
  value="$(sed -nE 's/^[A-Z_]*(PASSWORD|KEYS)=(k[0-9]+:)?//p' "$f" | head -n 1)"
  [ -n "$value" ] || fail "test setup: no value in $f"
  log | has -F -- "$value" && fail "a value from $(basename "$f") reached the deploy log"
done
echo "OK: a lost production server is rebuilt from its own backup, only on an empty server and only from a sound file, with every switch off and the mail and payments workers waiting"
