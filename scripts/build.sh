#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
(cd web && npm ci && npm run build)
cp -r web/dist/. backend/public/
cd backend
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
php artisan optimize
