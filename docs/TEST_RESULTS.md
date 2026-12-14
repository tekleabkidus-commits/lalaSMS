# Verification record

Initial application checkpoint `a3295bca289e6ff6941b7f8602561e9c8bc5dbd8` on `feat/lalasms-core`.

| Check | Observed result |
|---|---|
| PR #1 baseline | 3 tests, 12 assertions passed before integration |
| `cd backend && vendor/bin/phpunit` | 20 tests and 178 assertions passed on PHP 8.4.28 and PostgreSQL 17 |
| Synthetic batch, included in PHPUnit | 1,000 generated messages, 100 simulated handoffs, 10 unknown then reconciled, duplicate receipts, exactly 100 ledger charges and 900 still queued. Last run took 3.952 seconds within a test transaction |
| `cd web && npm test` | 2 tests passed for navigation and CSV escaping |
| `cd web && npm run build` | Type checking and Vite production build passed. Lucide emitted bundler directive warnings |
| `cd web && npm run e2e` | 1 Chromium workflow passed covering owner login, tenant creation, tenant login, contact and opt-out. Includes a narrow viewport check |
| Gradle 8.11.1 with JDK 21 | Debug, staging, unsigned release and debug instrumentation APK builds passed. One recovery JVM test passed. Gradle warned about unavailable native library stripping |
| APK checks | Debug v2 signature verified. Manifest inspection found no SEND_SMS permission. Local SHA-256 files verified. CI builds have their own checksums |
| Dependency checks | npm audit reported zero vulnerabilities. Composer validate passed. Local Composer audit API blocked by HTTP 403. Dry-run Roave advisory check 7ce6c4d passed against the lockfile after updating the patch level. GitHub backend jobs including composer audit passed |
| Infrastructure | Redis PING, Horizon startup and status, scheduler and database migrations succeeded. Local stage built with no dev PHP dependencies and caches enabled. Rolled back and reapplied the latest migration on an isolated database. `tests/smoke.sh` verified the application shell, health, PostgreSQL, Redis, live flag, 401 and CSRF 419 |
| Backup | Encrypted a local browser fixture database and verified its checksum. Restored into a fresh database and checked migration, tenant and ledger counts. The fixture held two tenants and no ledger transactions. No production data used |

The measured batch is a software correctness check. It is not a concurrency test or a carrier capacity measurement. HTTP webhook delivery was tested with a fake HTTP receiver. No live SMS, local Android instrumentation execution, carrier receipt, hosted staging, signing ceremony or production rollout occurred.

The journal update after `1774cb6` adds the twentieth PHPUnit test, a second SQLite instrumentation test, and a separate GitHub Actions emulator job. Inspect the **journal** job at the target revision for device-test results. APK compilation alone does not execute those tests.
