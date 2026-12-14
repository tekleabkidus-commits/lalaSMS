# Development status

Branch `feat/lalasms-core` builds on open PR #1 (5a63625) over main (71d8659).
Inspected both refs and all tracked files. Baseline PHPUnit passed 3 tests / 12 assertions.
Laravel 12, Sanctum and Horizon installed. PostgreSQL migrations passed and Redis answered PING.
Next implement scoped accounts and management APIs. No live sending or deployment.

PR #2, foundation commit b0422fa214d266f0f5e145559b938b4ddbdc217a. PostgreSQL schema, web session authentication, platform and tenant role checks, suspension and wallet adjustment APIs. PHPUnit 6 tests, 30 assertions passed. Next device enrollment, inventory and portal integration.

After 2576de9 on PR #2, device enrollment, rotating hashed credentials, heartbeats, dedicated/shared assignment controls and native Compose monitoring are implemented. Contact intake and draft API added. PHPUnit passed 7 tests / 42 assertions. Android debug build, signature verification and 1 JVM test passed. No emulator or pilot tested. Next validate intake and implement dispatch simulation.

After 8d78d76 on PR #2, simulated handoff, immutable charges, reconciliation, consent checks, cancellation and scoped Sanctum HTTP APIs passed 13 tests / 110 assertions overall. Android staging, unsigned release and instrumentation APK builds passed. Next implement backoffice workflows, delivery webhooks and browser testing.

After 52840e5 on PR #2, React role-based portals, forms, dashboard and exports built. Vitest 2/2 and Chromium tenant creation through opt-out flow passed. Next MFA, signed webhook delivery, security and operations.

After 17a65c6 on PR #2, optional TOTP, revocation and HTTPS webhook outbox with HMAC signatures implemented. Patched local PHP to 8.4.28. PHPUnit 15/15, Vitest 2/2, Chromium 1/1, schedule:run and composer validate passed. Local Composer audit endpoint denied (403), Roave conflict check passed. Next validate CI, load, restore and release procedures.

After b01eaec (GitHub backend, browser and Android jobs passed) added tenant usage filters, simulation invoices, health and notifications, device-specific journal synchronization and backup tools. 18 PHPUnit tests / 155 assertions passed on PostgreSQL including a 1,000-draft simulation. Vitest 2/2 and Android builds passed. Browser database encrypted and restored locally. Next finish deployment rehearsal and operator documentation. Pilot access, release signing and hosting remain unavailable.

After 0f6cb26, added owner-only SIM policies, pool grouping, contact group and template shortcuts, tenant quiet hours, release notices and subscription-specific Android segment preview. PHPUnit 19 tests / 166 assertions, Vitest 2, Chromium 1 and JVM 1 passed. All APK variants built. Next verify the full clean build in staging and finish operator handover.

## Current application checkpoint

`a3295bca289e6ff6941b7f8602561e9c8bc5dbd8` on `feat/lalasms-core` in [PR #2](https://github.com/tekleabkidus-commits/lalaSMS/pull/2). The following documentation commit adds operator instructions and a smoke check. Use `git rev-parse HEAD` for the documentation tip.

Local deployment rehearsal passed from a clean archive. See [results](TEST_RESULTS.md). No external deployment, live SMS permission, production key or physical pilot. Next implement durable device acknowledgement and run restart instrumentation as described in [handover](HANDOVER.md). [Remaining release gates](ROADMAP.md) are open.

## Journal synchronization

After `1774cb6` on PR #2, unacknowledged simulated events are retained and scoped to the enrolled device. Android persists each batch before acknowledging it. Replay and cross-device denial passed in the 20-test PHP suite (178 assertions). Local Gradle builds and the JVM test were rerun. Check the GitHub journal job for emulator results. Next run the physical-device checklist under approved pilot conditions. No transport, hosted deployment or signing key is enabled.

## Rate-limit fix

Application code checkpoint `1c9824a2dc78858974bcd64bc936708c09377ee7`, followed by the rate-limit regression fix in this commit on `feat/lalasms-core`, PR #2. The suite passed 21 tests / 202 assertions and the browser navigation sweep passed. See TEST_RESULTS.md for concurrency and outage checks. Use `git rev-parse HEAD` for the exact fix revision. Next obtain authorized physical hardware, staging access and pilot prerequisites. No live SMS or production readiness claim.

## Hosted instrumentation

At a2dc5fd the two backend jobs, browser workflow and Android build passed on GitHub. The earlier API 35 emulator timed out before test execution. The updated workflow uses an isolated API 34 AVD, starts ADB first, reports startup diagnostics and checks the two named JUnit results. See the journal job on the current PR tip for its outcome.

## 0.2.0 staging pilot

See [the pilot guide](PILOT.md). Earlier statements about simulation-only builds still apply to debug and release. Staging now contains a live, default-role SMS handler and reviewed phone jobs. This version is for controlled tests on dedicated handsets only. No phone or carrier testing has been performed.
