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

## Further checks after 1c9824a

- Rapid navigation through platform pages reproduced an HTTP 429 on Security. Added distinct limiter prefixes and a regression test checking both separation and enforcement. The updated suite passed 21 tests with 202 assertions. Chromium then exercised sign-in, 18 platform sections and a narrow overview against the cached build.
- In an isolated staged database, 12 competing simulator requests for the same queued message produced one handoff, 11 conflicts, one charge and one attempt. Twelve concurrent sent callbacks left one sent receipt. This used parallel PHP processes, separate from the PHPUnit batch.
- In an isolated process with unreachable database and queue ports, both clients raised connection errors. Three pending PostgreSQL events remained after the Redis failure. With connectivity restored, the Redis worker processed them. The endpoint was deliberately unapproved, so no external HTTP request was made and no event was marked delivered.
- Built from a clean source archive including the journal migration, verified the readiness smoke test and rolled back and reapplied the journal migration in a disposable staging database. No hosted rollout performed.

## 0.2.0 staging pilot

- PostgreSQL test database with PHPUnit ran 27 tests and 310 assertions successfully. Pilot tests exercise authorization, cross-device denial, stale approval, consent changes, multipart results and replay, encrypted reply storage, tenant isolation, suppression and bounded retry drafts.
- Web build, two Vitest tests and one Playwright test of tenant setup and consent passed. The browser test does not exercise live sending.
- Three Android JVM tests passed, including multipart aggregation. Built debug, staging, release and the debug instrumentation APK. Staging lint completed with zero errors and 31 warnings. The staging signature verified. Only staging declares SEND_SMS.
- No device or emulator was attached. Android instrumentation, SIM operation, default role handover, real carrier delivery and MMS remain unverified.

## 0.3.0 navy interface

- The Android debug, release, staging and debug instrumentation APK builds completed. Three JVM tests passed. Staging lint reported zero errors and 29 warnings. The v2 debug signature verified with the same certificate as the 0.2.0 staging APK.
- Four Chromium workflows passed. Three load the exact staging interface files with a simulated Android message port. They cover onboarding, monitor mode, SMS text escaping, selection of a second SIM, confirmation, report details, retry drafts, theme switching and campaign review and pause. The other workflow exercises tenant setup and consent. Two web unit tests and the production web build passed.
- Visual review used fixture data at 412, 360 and 320 CSS pixels wide. System bars, the keyboard and role requests are provided by Android. The device test and physical carrier checks are still outstanding. No live messages were sent.
- Laravel passed 27 tests and 312 assertions, including a check that the campaign queue metadata omits message text and phone numbers.

## Laravel Cloud application directory

- Installed dependencies with development packages excluded from a clean export of the backend directory. PHP 8.4, Laravel 12, PostgreSQL 17 and Redis were used for the local rehearsal.
- Applied all ten migrations, created one owner without an interactive prompt, removed both temporary settings and reapplied deployment commands. No duplicate owner was created. The scheduler ran, Horizon started and readiness reported healthy PostgreSQL and Redis with live sending disabled.
- Chromium verified the compiled dashboard, owner login, CSRF, the Devices page and sign-out from one origin. The PHP suite passed 29 tests and 328 assertions. Both web unit tests and all four browser workflows passed.
- These checks run outside the hosted Laravel Cloud account. Cloud resource connections, billing, external HTTPS and phone pairing require verification in the selected environment.

## Laravel Cloud startup on PHP 8.6

- A clean production dependency install of fbaffbf under PHP 8.6.0 reproduced HTTP 500 on GET /up with the missing create_sid warning in Laravel 12.77.0. With Laravel 13.46.0, the same check returned HTTP 200 on 15 consecutive requests at one-second intervals.
- The replacement release kept encrypted database sessions, Redis-backed maintenance and cache, and the original /up probe. Readiness, sign-in after rotating a test owner's password, Devices and sign-out passed in Chromium with PostgreSQL 17 and Redis. The PHP suites on 8.4.28 and 8.6.0 each passed 32 tests and 351 assertions. All four browser workflows passed.
- Composer validation and the Roave advisory conflict check passed. The workspace proxy returned HTTP 403 for the separate Packagist audit endpoint. The hosted deployment must be checked in Laravel Cloud.
