#!/usr/bin/env bash
# Proves write-age-identity.sh: every usual way of pasting the key works, the
# usual mistakes are named without printing the value, and the workflows use it.
#   deploy/production/test-write-age-identity.sh   (needs age)
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
script="$here/write-age-identity.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

age-keygen -o "$work/key.txt" 2>/dev/null
age-keygen -o "$work/other.txt" 2>/dev/null
pub="$(age-keygen -y "$work/key.txt")"
secret="$(grep '^AGE-SECRET-KEY-1' "$work/key.txt")"
other_secret="$(grep '^AGE-SECRET-KEY-1' "$work/other.txt")"
echo "paxoficloud-backup v1" | age -r "$pub" -o "$work/bundle.age"

# accepted <name> <secret value> [<recipient>]
accepted() {
  rm -f "$work/id.txt"
  BACKUP_AGE_IDENTITY="$2" "$script" "$work/id.txt" "${3-$pub}" >"$work/out" 2>&1 || fail "$1 was refused: $(cat "$work/out")"
  [ "$(age -d -i "$work/id.txt" "$work/bundle.age")" = "paxoficloud-backup v1" ] || fail "$1 does not decrypt"
  [ "$(stat -c %a "$work/id.txt")" = 600 ] || fail "$1: identity file is not private"
}
# refused <name> <secret value> <expected words> [<recipient>]
refused() {
  rm -f "$work/id.txt"
  if BACKUP_AGE_IDENTITY="$2" "$script" "$work/id.txt" "${4-$pub}" >"$work/out" 2>&1; then fail "$1 was accepted"; fi
  grep -q "$3" "$work/out" || fail "$1 did not say '$3': $(cat "$work/out")"
  [ ! -e "$work/id.txt" ] || fail "$1 left an identity file"
  for v in "$secret" "$other_secret" "$pub"; do ! grep -qiF "$v" "$work/out" || fail "$1 printed a key"; done
}

accepted "the key line" "$secret"
accepted "the whole key file" "$(cat "$work/key.txt")"
accepted "the key file with Windows line endings" "$(sed 's/$/\r/' "$work/key.txt")"
accepted "a byte-order mark" $'\xef\xbb\xbf'"$secret"
accepted "spaces and a trailing newline" $'  '"$secret"$'  \n\n'
accepted "quotes" "\"$secret\""
accepted "a label" "BACKUP_AGE_IDENTITY=$secret"
accepted "lower case" "$(tr '[:upper:]' '[:lower:]' <<<"$secret")"
accepted "no recipient to compare" "$secret" ""
grep -q 'was not compared' "$work/out" || fail "a missing recipient is not mentioned"

refused "empty" "" "is empty"
refused "only spaces" $'  \n ' "is empty"
refused "the public key" "$pub" "PUBLIC key"
refused "the age-keygen output line" "Public key: $pub" "PUBLIC key"
refused "a cut key" "${secret:0:60}" "cut short"
refused "a changed character" "${secret:0:40}$( [ "${secret:40:1}" = Q ] && echo P || echo Q )${secret:41}" "cannot read"
refused "two keys" "$secret"$'\n'"$other_secret" "2 different private keys"
refused "the other key pair" "$other_secret" "different key pair"
refused "a post-quantum key" "AGE-SECRET-KEY-PQ-1QQQQ" "post-quantum"
refused "something else" "hello" "does not contain an age private key"

# Both places that decrypt a backup on a runner go through the script.
for wf in restore-drill.yml deploy-production.yml; do
  f="$here/../../.github/workflows/$wf"
  # shellcheck disable=SC2016 # the workflow text itself, not an expansion
  grep -q 'deploy/production/write-age-identity.sh "$RUNNER_TEMP/identity.txt" "$BACKUP_AGE_RECIPIENT"' "$f" || fail "$wf does not write the identity with write-age-identity.sh"
  ! grep -q 'printf .*BACKUP_AGE_IDENTITY' "$f" || fail "$wf still writes the secret directly"
done
echo "write-age-identity: all checks passed"
