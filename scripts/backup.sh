#!/usr/bin/env bash
set -euo pipefail
umask 077
: "${PGDATABASE:?Select source database}" "${BACKUP_RECIPIENT:?Provide a verified GPG recipient fingerprint}"
out=${1:?Supply a new output path}
set -C
pg_dump -Fc --no-owner --no-acl | gpg --batch --encrypt --recipient "$BACKUP_RECIPIENT" > "$out"
sha256sum "$out" > "$out.sha256"
