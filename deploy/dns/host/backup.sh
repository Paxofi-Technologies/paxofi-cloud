#!/usr/bin/env bash
# Nightly backup of the hidden primary (NS-12): a consistent dump of the
# PowerDNS database, encrypted on this host to the offline backup PUBLIC key,
# uploaded to the DNS backup bucket as dns/<UTC stamp>.pxbk. The time of the
# last good backup goes to state/backup-last, which the canary publishes.
# Output carries object names and sizes only.
set -euo pipefail
umask 077
BASE="${PAXOFI_DNS_BASE:-/opt/paxofi-dns}"
ENV_FILE="$BASE/dns.env"
setting() { sed -n "s/^$1=//p" "$ENV_FILE" | head -n 1; }
fail() { echo "DNS backup failed: $*" >&2; exit 1; }

endpoint="$(setting BACKUP_S3_ENDPOINT)"
bucket="$(setting BACKUP_S3_BUCKET)"
key_id="$(setting BACKUP_S3_ACCESS_KEY_ID)"
secret="$(setting BACKUP_S3_SECRET_ACCESS_KEY)"
recipient="$(setting BACKUP_AGE_RECIPIENT)"
state="$(setting DATA_DIR)/state"
[[ "$endpoint" =~ ^https://[a-z0-9.:-]{3,253}$ ]] || fail "BACKUP_S3_ENDPOINT malformed"
[[ "$bucket" =~ ^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$ ]] || fail "BACKUP_S3_BUCKET malformed"
[[ "$key_id" =~ ^[A-Za-z0-9]{16,128}$ ]] || fail "BACKUP_S3_ACCESS_KEY_ID malformed"
[[ "$secret" =~ ^[A-Za-z0-9/+]{16,128}$ ]] || fail "BACKUP_S3_SECRET_ACCESS_KEY malformed"
[[ "$recipient" =~ ^age1[a-z0-9]{58}$ ]] || fail "BACKUP_AGE_RECIPIENT malformed"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
stamp="$(date -u +%Y%m%dT%H%M%SZ)"

# The password stays inside the MySQL container.
docker compose --env-file "$ENV_FILE" -f "$BASE/primary/compose.yaml" ${PAXOFI_DNS_COMPOSE_OVERRIDE:+-f "$PAXOFI_DNS_COMPOSE_OVERRIDE"} exec -T mysql sh -c '
  MYSQL_PWD="$MYSQL_PASSWORD" exec mysqldump -h 127.0.0.1 -u pdns --single-transaction --quick --hex-blob \
    --no-tablespaces --triggers --default-character-set=utf8mb4 pdns' \
  | gzip -6 > "$work/dns.sql.gz" || fail "the database dump did not finish"
gzip -dc "$work/dns.sql.gz" | tail -n 1 | grep -q '^-- Dump completed' || fail "the database dump is incomplete"
age -r "$recipient" -o "$work/dns.pxbk" "$work/dns.sql.gz" || fail "encryption"

# -K - reads the credentials from stdin, so they never show in ps.
printf 'user = "%s:%s"\n' "$key_id" "$secret" | curl -fsS -m 300 --retry 3 -K - \
  --aws-sigv4 "aws:amz:auto:s3" -H "x-amz-content-sha256: UNSIGNED-PAYLOAD" \
  -T "$work/dns.pxbk" "$endpoint/$bucket/dns/$stamp.pxbk" -o /dev/null || fail "upload"

date -u +%s > "$work/last"
install -m 0644 "$work/last" "$state/.backup-last.new"
mv "$state/.backup-last.new" "$state/backup-last"
echo "DNS backup OK: dns/$stamp.pxbk ($(stat -c %s "$work/dns.pxbk") bytes)"
