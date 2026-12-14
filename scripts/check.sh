#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
(cd backend && composer validate --strict && vendor/bin/phpunit)
(cd web && npm test && npm run build && npm run e2e)
(cd android && ./gradlew :app:testDebugUnitTest :app:assembleDebug :app:assembleDebugAndroidTest :app:assembleRelease :app:assembleStaging :app:lintStaging)
