# Operations and Laravel Cloud

## Environment contract

For a GitHub import, follow the [Laravel Cloud setup guide](LARAVEL-CLOUD.md). This document covers staging operations and recovery. Use isolated Laravel Cloud applications, credentials, APP_KEY, databases, Redis and webhook approvals for staging and production. Connect the GitHub repository, select a reviewed revision and require the approval gate for production. Disable automatic production deploys. On Laravel Cloud select `/backend` as the application directory and use the included compiled web dashboard. Serve only the `public` directory inside it. Never serve the repo root.

Use patched PHP 8.4 with pdo_pgsql, Redis, pcntl, posix, XML, ZIP, curl, mbstring and standard Laravel modules. Build with Node 24 and Composer 2. Attach PostgreSQL 17 with TLS and private managed Redis with no eviction of queue data. Use managed secrets. Never copy production records to development.

| Setting | Required value |
|---|---|
| APP_ENV | staging or production |
| APP_URL | canonical HTTPS origin |
| APP_DEBUG | false |
| APP_KEY | unique stable key from `php artisan key:generate --show` in a private terminal |
| DB_CONNECTION | pgsql |
| DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD | managed connection details or DB_URL |
| DB_SSLMODE | verify-full with the trusted server CA and matching host |
| REDIS_URL | private Redis connection with TLS |
| CACHE_STORE, APP_MAINTENANCE_STORE | database |
| APP_MAINTENANCE_DRIVER | cache |
| QUEUE_CONNECTION | redis |
| SESSION_DRIVER, SESSION_ENCRYPT, SESSION_SECURE_COOKIE | database, true, true |
| LOG_CHANNEL, LOG_LEVEL | stderr, warning |
| MAIL_MAILER and provider settings | verified transactional mail for password resets |
| WEBHOOK_DESTINATIONS | exact approved endpoints as JSON keyed by tenant ID, default {} |

Set the environment before caching configuration. Enforce HTTPS, HSTS and host validation at ingress. Do not allow external access to the database or Redis. Keep backups of APP_KEY in an independent key vault. Losing this key loses MFA and webhook credentials.

## Commands

The following commands are for a separate pipeline running from the full repository root. For a Cloud deployment from `/backend`, use the [directory-specific build and deploy commands](LARAVEL-CLOUD.md#3-build-and-deploy). Use a fresh build directory. If Cloud provides secrets only at runtime, move the optimize step to deploy. Run migrations once per deployment with a tested backup and no concurrent deploy.

```sh
./scripts/build.sh
cd backend && php artisan migrate --force && php artisan horizon:terminate
cd backend && php artisan horizon
cd backend && php artisan schedule:run
```

Supervise Horizon with automatic restart and invoke schedule:run once per minute. Use a single scheduler or shared cache locks. Redis jobs deliver signed notifications only. No process sends SMS. Use `cd backend && php artisan lala:owner owner@example.org` on a secure interactive console to initialize the first account. Use your own email. No default password exists.

```sh
curl --fail --silent --show-error "$APP_URL/up"
curl --fail --silent --show-error "$APP_URL/ready"
cd backend
php artisan migrate:status
php artisan horizon:status
php artisan schedule:list
php artisan queue:failed
```

Verify live_sms is false and both dependencies are healthy. Monitor Horizon as platform owner at `/horizon`. Check webhooks that reached six attempts, stale devices, unconfirmed messages, failed jobs, backup freshness and low balances. Review delayed events with receivers before retry. Never replay uncertain SMS. Validate sign-in, tenant isolation, opt-out and simulation on staging before any release.

## Recovery

Provide PGHOST, PGPORT, PGUSER, PGDATABASE and protected PostgreSQL authentication. Import and independently verify a backup recipient's public key, set BACKUP_RECIPIENT to the fingerprint, and use a new path each time. Retain encrypted output and checksum together in immutable storage. Schedule managed snapshots and point-in-time recovery separately. Test with an isolated restore server and the recovery key.

```sh
./scripts/backup.sh /secure/lala-backup.pg.gpg
./scripts/restore-test.sh /secure/lala-backup.pg.gpg
```

The restore command creates a new uniquely named database. Reconcile counts and transaction balances, test MFA decryption and run smoke checks with outbound delivery isolated. Leave the source untouched. On incident, pause new campaigns and workers, preserve attempts and audit evidence, route to the previous compatible artifact and restart workers. Prefer an additive forward migration for schema incompatibility. Do not execute migrate:fresh, resets or blind down migrations in production. Before reopening, reconcile every uncertain attempt, event ID and ledger entry since the restore point. Backups and one migration rollback were exercised locally only.
