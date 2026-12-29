#!/usr/bin/env bash
# Restore drill for a PaxofiCloud production backup (PRODUCTION-GO-LIVE §5,
# deploy threat model PR-10). Proves that a backup can be decrypted, is
# complete, imports into a fresh MySQL and passes the application's own
# integrity checks. It never touches the production host or database.
#
#   restore-test.sh <backup.pxbk> <age-identity-file> <php-image> [<object name>]
#
# With the object name (daily/20270106.pxbk), the time inside the backup must
# match it, so an old backup under a new name is refused (§13, RS-4).
#
# Steps: decrypt with the age identity; check the manifest's SHA-256 of both
# parts; check the secrets archive holds the key files a restore needs; start
# a throwaway MySQL (same pinned image as production) and Redis on a private
# network; import the dump as the schema owner; run, with the release image,
# `migrate:status`, `audit:verify` and `ledger:verify` against it.
# Prints counts and results only; the decrypted files are removed on exit.
set -euo pipefail
umask 077

bundle="${1:?usage: restore-test.sh <backup.pxbk> <age-identity-file> <php-image>}"
identity="${2:?age identity file required}"
php_image="${3:?php image required (paxoficloud-php:<sha>)}"
# The images production runs, read from its container set, so the restore
# drill always proves the versions production is on.
compose="$(dirname "${BASH_SOURCE[0]}")/compose.yaml"
mysql_image="$(sed -nE 's/^ +image: (mysql:[^ ]+@sha256:[0-9a-f]{64})$/\1/p' "$compose")"
redis_image="$(sed -nE 's/^ +image: (redis:[^ ]+@sha256:[0-9a-f]{64})$/\1/p' "$compose")"
if [ "$(wc -w <<<"$mysql_image")" -ne 1 ] || [ "$(wc -w <<<"$redis_image")" -ne 1 ]; then
  echo "Expected one pinned MySQL and one pinned Redis image in $compose" >&2
  exit 1
fi
object="${4:-}"
tag="pxrestore-$$"
work="$(mktemp -d)"

cleanup() {
  docker rm -f "$tag-mysql" "$tag-redis" >/dev/null 2>&1 || true
  docker network rm "$tag" >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

echo "== decrypt and check the manifest"
age -d -i "$identity" "$bundle" | tar -C "$work" -xf - manifest.txt database.sql.gz secrets.tar.gz \
  || fail "the backup could not be decrypted with this identity"
head -n 1 "$work/manifest.txt" | grep -qx 'paxoficloud-backup v1' || fail "unknown backup format"
grep -E '^(created|release)=' "$work/manifest.txt"
(cd "$work" && grep -E '  (database\.sql\.gz|secrets\.tar\.gz)$' manifest.txt | sha256sum -c --quiet -) || fail "a part does not match its checksum"
gzip -dc "$work/database.sql.gz" | tail -n 1 | grep -q '^-- Dump completed' || fail "the database dump is incomplete"

if [ -n "$object" ]; then
  named="${object#*/}"
  [[ "$(sed -n 's/^created=//p' "$work/manifest.txt")" == "${named%.pxbk}"* ]] || fail "the backup inside $object was made at another time than its name says"
fi

echo "== the secrets a restore needs are present"
listing="$(tar -tzf "$work/secrets.tar.gz")"
for f in app.env owner.env mysql.env identity-keys.env provider-credential-keys.env payments-credential-keys.env outbox-secret.env outbox-public.env; do
  grep -qx "./$f" <<<"$listing" || fail "secrets archive lacks $f"
done
# Backups from before migration 0095 hold no encrypted contacts and no key for them (PV-390).
if [ "$(gzip -dc "$work/database.sql.gz" | grep -c '^  `sealed` text')" -gt 0 ]; then
  grep -qx "./contact-data-keys.env" <<<"$listing" || fail "secrets archive lacks contact-data-keys.env"
fi
echo "secrets archive: $(wc -l <<<"$listing") entries, all required key files present"

echo "== import into a throwaway MySQL"
owner_pw="restore-$(openssl rand -hex 16)"
docker network create --internal "$tag" >/dev/null
docker run -d --name "$tag-mysql" --network "$tag" \
  -e MYSQL_RANDOM_ROOT_PASSWORD=yes -e MYSQL_DATABASE=paxoficloud -e MYSQL_USER=paxoficloud -e MYSQL_PASSWORD="$owner_pw" \
  "$mysql_image" --character-set-server=utf8mb4 --collation-server=utf8mb4_0900_ai_ci --default-time-zone=+00:00 \
  --sql-mode=STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,ONLY_FULL_GROUP_BY >/dev/null
docker run -d --name "$tag-redis" --network "$tag" "$redis_image" >/dev/null
for _ in $(seq 1 60); do
  # Over TCP: the image's first, temporary server answers only on its socket.
  docker exec -e MYSQL_PWD="$owner_pw" "$tag-mysql" mysql -h 127.0.0.1 -u paxoficloud -e 'SELECT 1' paxoficloud >/dev/null 2>&1 && break
  sleep 2
done
gzip -dc "$work/database.sql.gz" | docker exec -i -e MYSQL_PWD="$owner_pw" "$tag-mysql" mysql --binary-mode --default-character-set=utf8mb4 -h 127.0.0.1 -u paxoficloud paxoficloud \
  || fail "the dump did not import"
tables="$(docker exec -e MYSQL_PWD="$owner_pw" "$tag-mysql" mysql -N -u paxoficloud -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'paxoficloud'" 2>/dev/null)"
echo "imported tables: $tables"
[ "${tables:-0}" -gt 0 ] || fail "no tables imported"

echo "== application integrity checks with $php_image"
app() {
  docker run --rm --network "$tag" --read-only --tmpfs /tmp \
    -e APP_ENV=staging -e DB_DSN="mysql:host=$tag-mysql;port=3306;dbname=paxoficloud;charset=utf8mb4" \
    -e DB_USERNAME=paxoficloud -e DB_PASSWORD="$owner_pw" -e REDIS_HOST="$tag-redis" -e REDIS_PORT=6379 \
    "$php_image" php bin/paxoficloud "$@"
}
# Exit 2 means the backup is older than this release: apply the newer
# migrations to the throwaway copy, as a real restore would. Any other failure
# (a changed or missing migration) is a failed drill.
status=0
app migrate:status || status=$?
if [ "$status" -eq 2 ]; then
  echo "== the backup is older than this release: applying the newer migrations"
  app migrate || fail "the newer migrations did not apply to the restored database"
  status=0
  app migrate:status || status=$?
fi
[ "$status" -eq 0 ] || fail "migrate:status failed on the restored database"
app audit:verify || fail "the audit chain of the restored database is broken"
app ledger:verify || fail "the ledger of the restored database is inconsistent"

echo "OK: backup $(sed -n 's/^created=//p' "$work/manifest.txt") decrypts, is complete, imports and passes the audit and ledger checks"
