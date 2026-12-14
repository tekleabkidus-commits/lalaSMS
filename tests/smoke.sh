#!/usr/bin/env bash
# Readiness check for an isolated staging deployment.
set -euo pipefail
origin=${1:?Supply the staging origin}
curl -fsS "$origin/up" >/dev/null
curl -fsS "$origin/ready" | php -r '
$d=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
if($d["database"]!==true||$d["redis"]!==true||$d["live_sms"]!==false) exit(1);'
curl -fsS "$origin/" | grep -F 'LalaSMS' >/dev/null
status=$(curl -sS -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$origin/api/v1/balance")
test "$status" = 401
status=$(curl -sS -o /dev/null -w '%{http_code}' -X POST -H 'Accept: application/json' "$origin/login")
test "$status" = 419
echo 'Simulation readiness, application shell, token authentication and CSRF checks passed.'
