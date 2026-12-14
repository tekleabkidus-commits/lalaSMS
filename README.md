# LalaSMS

**[Download LalaSMS Pilot 0.3.0 for Android](https://github.com/tekleabkidus-commits/lalaSMS/raw/refs/heads/main/Applications%20of%20Android/LalaSMS-0.3.0.apk)** · [Applications of Android](Applications%20of%20Android/) · [Design files and screenshots](docs/design/LalaSMS-UI.zip)

Laravel and React administration with an Android SMS pilot. **Staging can send billable texts on a dedicated test phone.** Debug and unsigned release still monitor simulated traffic. Business phone jobs are disabled by default. Read the [pilot setup and limitations](docs/PILOT.md) before installing. MMS media is unsupported.

[Install on Laravel Cloud](docs/LARAVEL-CLOUD.md) using the **/backend** application directory. The web dashboard is bundled with Laravel.

## Local development

Use a patched PHP 8.3+ CLI with PostgreSQL PDO, Redis, ZIP, pcntl, posix, XML, curl, mbstring, intl and standard Laravel extensions. Use Composer 2, Node 24, PostgreSQL 17 and Redis 7. Docker Compose is optional. Use the existing checkout.

```sh
# Set DB_PASSWORD securely in your shell first
docker compose -f infrastructure/compose.yaml up -d
docker compose -f infrastructure/compose.yaml exec postgres createdb -U lala lala_test
docker compose -f infrastructure/compose.yaml exec postgres createdb -U lala lala_browser
cd backend
cp -n .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan lala:owner owner@example.org
php -S 127.0.0.1:8100 -t public
```

Use your own email for the interactive owner prompt. Keep the same database settings in each shell. Generate a key only on first installation. Set mail delivery before relying on resets. Start these in separate terminals from the repository root.

```sh
cd web && npm ci && npm run dev -- --host 127.0.0.1
cd backend && php artisan horizon
cd backend && php artisan schedule:work
```

Sign in at the address Vite prints. Development uses port 5173. Under **Security**, obtain an authenticator key, save it securely, then enable MFA with your password and current TOTP. Each valid code can only be used once.

## First simulation

1. **Tenants → Add tenant** creates a tenant and its owner. Share credentials out of band. In **Wallets**, set the price in minor units, free segments, daily and monthly segment limits, and any approved credit. Zero quotas block submission. Use simulated balances only.
2. Sign in as a tenant owner or administrator and choose **Devices → Enroll device**. Pair with the server address and one-time code shown. Follow [Android setup](docs/ANDROID_SETUP.md) for SIM discovery. Under **SIM cards → Set policy**, the platform owner records the approved limits and reference. Approval automatically assigns the SIM to the device’s tenant. Existing platform phones retain their manual assignments.
3. As tenant owner, add a synthetic contact and record consent with its source. Import CSV or XLSX with columns `phone,name,group` using text for numbers. Imports never grant consent. An opt-out stays suppressed even if a later consent entry exists.
4. Under **Campaigns → New campaign**, enter a name and choose **Create campaign**. Open **Add message** to choose a sender, registered numbers or a group, the SMS text and an optional schedule. Save the draft. Add more messages to the same campaign as needed. Review recipients and approve each draft separately. The scheduler activates due messages. Quiet hours are local to the tenant. Quotas reset at UTC boundaries.
5. In the platform console choose **Messages → Simulate** for an eligible queued record. Use **Attempts → Simulate result** to model events. A successful send and confirmed delivery are separate events. After five minutes without a result the scheduler marks the outcome unconfirmed. Never requeue an uncertain attempt.

## Verification and operations

Run `cd backend && vendor/bin/phpunit` with an uncached testing configuration. Tests rebuild only the disposable `lala_test` database. For browser tests install Chromium with `cd web && npx playwright install chromium` or set `CHROMIUM_PATH`. Stop development listeners on ports 8100 and 5173 first. The E2E suite writes synthetic users to `lala_browser`. Run `scripts/check.sh` from the root with Android prerequisites installed.

See [architecture](docs/ARCHITECTURE.md), [API](docs/API.md), [deployment](docs/DEPLOYMENT.md), [security](docs/SECURITY.md), [tests](docs/TEST_RESULTS.md), [status](docs/DEVELOPMENT_STATUS.md), [roadmap](docs/ROADMAP.md) and [handover](docs/HANDOVER.md).
