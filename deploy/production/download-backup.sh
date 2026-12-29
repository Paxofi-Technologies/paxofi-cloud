#!/usr/bin/env bash
# Downloads one encrypted backup from the backup bucket with a signed S3
# request, for the restore drill and for a restore (deploy threat model PR-10,
# §13). The BACKUP_S3_* settings come from the environment; the credentials
# reach curl on standard input, never on its command line.
#   download-backup.sh <object, or "" for the newest daily backup> <file>
# Prints the object name on standard output; name and size on standard error.
set -euo pipefail
umask 077

object="${1-}"
file="${2:?usage: download-backup.sh <object or \"\"> <file>}"
if [ -n "$object" ] && ! [[ "$object" =~ ^(hourly/[0-9]{8}T[0-9]{6}Z|daily/[0-9]{8})\.pxbk$ ]]; then
  echo "::error::The backup name must look like daily/20270106.pxbk or hourly/20270106T010203Z.pxbk" >&2; exit 1
fi
s3() { printf 'user = "%s:%s"\n' "$BACKUP_S3_ACCESS_KEY_ID" "$BACKUP_S3_SECRET_ACCESS_KEY" \
  | curl -fsS -m 600 --retry 3 -K - --aws-sigv4 "aws:amz:auto:s3" -H "x-amz-content-sha256: UNSIGNED-PAYLOAD" "$@"; }
if [ -z "$object" ]; then
  object="$(s3 "$BACKUP_S3_ENDPOINT/$BACKUP_S3_BUCKET?list-type=2&prefix=daily/" | grep -oE '<Key>daily/[0-9]{8}\.pxbk</Key>' | sed -E 's#</?Key>##g' | sort | tail -n 1)" || true
  [ -n "$object" ] || { echo "::error::no daily backup found" >&2; exit 1; }
fi
s3 -o "$file" "$BACKUP_S3_ENDPOINT/$BACKUP_S3_BUCKET/$object"
echo "Downloaded $object ($(stat -c %s "$file") bytes)" >&2
echo "$object"
