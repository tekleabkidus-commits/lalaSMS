#!/usr/bin/env bash
set -euo pipefail
file=${1:?Encrypted backup required}
sha256sum -c "$file.sha256"
target=lala_restore_$(date +%s)_$$
createdb "$target"
echo "Restore database $target"
gpg --batch --decrypt "$file" | pg_restore --exit-on-error --single-transaction --no-owner --no-acl -d "$target"
psql -X -v ON_ERROR_STOP=1 -d "$target" -c 'select count(*) from migrations' -c 'select count(*) from tenants' -c 'select count(*) from ledger'
