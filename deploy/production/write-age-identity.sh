#!/usr/bin/env bash
# Writes the backup age identity from the BACKUP_AGE_IDENTITY secret to a file
# for restore-test.sh and the restore, and says plainly what is wrong with the
# secret when it is not the right private key (PRODUCTION-GO-LIVE §5).
#
#   BACKUP_AGE_IDENTITY=<secret> write-age-identity.sh <out-file> [<expected age1 recipient>]
#
# The secret is read from the environment, never from the command line. It may
# be the whole key file saved by age-keygen, or only its AGE-SECRET-KEY-1 line;
# a byte-order mark, Windows line endings, spaces, quotes or a label around the
# key are ignored. With the recipient (vars.BACKUP_AGE_RECIPIENT, the public
# key the server encrypts backups to), the key must belong to it.
# Messages describe the value; they never print it.
set -euo pipefail
umask 077

out="${1:?usage: write-age-identity.sh <out-file> [<expected age1 recipient>]}"
expected="${2:-}"
fail() { echo "::error::BACKUP_AGE_IDENTITY $*" >&2; exit 1; }

value="${BACKUP_AGE_IDENTITY:-}"
[ -n "${value//[[:space:]]/}" ] || fail "is empty. Add the private key from the backup key file as this secret."

# A standard age private key: AGE-SECRET-KEY-1 and 58 Bech32 characters.
# Bech32 is one case throughout, so a lower-case copy is the same key.
upper="$(printf '%s' "$value" | tr '[:lower:]' '[:upper:]')"
keys="$(grep -oE 'AGE-SECRET-KEY-1[02-9ACDEFGHJKLMNPQRSTUVWXYZ]{58}' <<<"$upper" | sort -u || true)"
count="$(grep -c . <<<"$keys" || true)"

if [ "$count" -eq 0 ]; then
  if grep -qiE 'AGE-SECRET-KEY-PQ-1' <<<"$value"; then
    fail "holds a post-quantum key (AGE-SECRET-KEY-PQ-1...). Backups use the standard key that age-keygen makes without -pq."
  elif grep -qE '(^|[^a-z0-9])age1[02-9ac-hj-np-z]{58}([^a-z0-9]|$)' <<<"$value"; then
    fail "holds the PUBLIC key (it starts with age1). Replace it with the PRIVATE key: the line that starts with AGE-SECRET-KEY-1 in the backup key file."
  elif grep -qiE 'AGE-SECRET-KEY' <<<"$value"; then
    fail "has a line that starts like a private key but is cut short or changed. Copy the whole AGE-SECRET-KEY-1 line again (74 characters)."
  else
    fail "does not contain an age private key. Add the line that starts with AGE-SECRET-KEY-1 from the backup key file (74 characters)."
  fi
fi
[ "$count" -eq 1 ] || fail "holds $count different private keys. Keep only the one that matches BACKUP_AGE_RECIPIENT."

printf '%s\n' "$keys" > "$out"
age-keygen -y "$out" >/dev/null 2>&1 || { rm -f "$out"; fail "holds a private key that age cannot read (a character was changed). Copy the AGE-SECRET-KEY-1 line again."; }

if [ -n "$expected" ]; then
  if [ "$(age-keygen -y "$out")" != "$expected" ]; then
    rm -f "$out"
    fail "is a different key pair from BACKUP_AGE_RECIPIENT, so it cannot open these backups. Use the private key from the same key file as that public key."
  fi
  echo "The private key matches BACKUP_AGE_RECIPIENT."
else
  echo "::warning::BACKUP_AGE_RECIPIENT is not set here, so the key was not compared with it."
fi
