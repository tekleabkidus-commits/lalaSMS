# Install LalaSMS on Laravel Cloud

Use a new test environment. The Android app installs on the phone. Laravel Cloud hosts the dashboard, API and workers. Business SMS jobs stay disabled with the settings below.

## 1. Import from GitHub

1. Choose the repository `tekleabkidus-commits/lalaSMS` and branch `main`.
2. In **Application directory**, choose **/backend** (Laravel PHP), then **Continue**. The compiled dashboard and its logo are already in the Laravel public directory. One application serves both the dashboard and API. The web document root is `public` within the selected directory.
3. Select PHP 8.4 or 8.6 with PostgreSQL PDO, PhpRedis, ZIP, XML, mbstring, curl, pcntl and posix. Use a fresh PostgreSQL 17 database and a Redis-compatible cache in the same region. Connect both to the environment. Check pricing before provisioning. Keep the services private and use TLS.
4. Keep automatic deployments off until the first installation is verified. Preserve the generated `APP_KEY`, the HTTPS application URL and all managed database and Redis connection values.

## 2. Configure the environment

Set each variable once. Merge these values into the environment without replacing managed credentials. Choose a unique private password of 14–72 ASCII characters. For a real deployment, use an email inbox you control.

```dotenv
APP_NAME=LalaSMS
APP_ENV=staging
APP_DEBUG=false
DB_CONNECTION=pgsql
APP_MAINTENANCE_DRIVER=cache
APP_MAINTENANCE_STORE=database
CACHE_STORE=database
QUEUE_CONNECTION=redis
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
LOG_CHANNEL=stderr
SMS_PILOT='{}'
WEBHOOK_DESTINATIONS='{}'
LALA_BOOTSTRAP_EMAIL=
LALA_BOOTSTRAP_PASSWORD=
```

Use one entry per key. PostgreSQL stores sessions, rate limits and the maintenance flag. Redis handles background work. Keep the Cloud-managed database and Redis connection details. The last two lines are temporary. Fill them before the initial deployment. Enter secrets only in the private environment settings. Keep them out of Git, build commands, command history and screenshots.

## 3. Build and deploy

The following commands run from the selected Laravel directory. Keep only one Composer installation step. Node and npm are unnecessary on Cloud for this version.

**Build commands**

```sh
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
```

**Deploy commands**

```sh
php artisan migrate --force
php artisan lala:bootstrap-owner --no-interaction
```

Click **Deploy**. The first command applies pending migrations. The second creates the initial owner and skips account changes if a platform owner already exists. If the environment has already deployed, update the commands and deploy the current main branch.

## 4. Verify the installation

1. At the generated HTTPS domain, open `/up` and `/ready`. Both should return HTTP 200. Readiness should show `{"database":true,"redis":true,"live_sms":false}`.
2. At the domain root, use the bootstrap email and password to sign in. Leave the authenticator code empty on the first sign-in. Verify that **Overview**, **Tenants** and **Devices** appear.
3. Save the login securely. Remove both `LALA_BOOTSTRAP_` settings and the bootstrap command, keep the migration command and deploy again. The existing owner remains. Enable MFA in **Security** and set up transactional email before relying on password recovery.
4. For scheduled processing, enable the scheduler once per minute. Configure a single supervised background process running `php artisan horizon` for Redis jobs. Check the cost of running background compute. Avoid an additional worker processing the same queue. Verify with `php artisan horizon:status` and `php artisan schedule:list`.
5. Create your tenant and sign in to that tenant’s portal. As a tenant owner or administrator choose **Devices → Enroll device**. On Android, open **Gateway → Device pairing**. Enter the HTTPS domain and one-time code shown in the portal. Sync the phone. The platform owner verifies the device and tenant under **SIM cards → Set policy**. Approval assigns the SIM to that tenant automatically. Keep business sending disabled during testing. See [the phone guide](PILOT.md) for precautions.

## Upgrading an existing installation

Back up PostgreSQL, deploy the updated main branch with **/backend** as the application directory and retain `php artisan migrate --force` in deploy commands. Keep your existing application key and database. Refresh any open dashboard tabs after deployment. No Android reinstall is required.

The migration preserves previous phones and SIM assignments under platform management. A new phone belongs to the tenant that enrolled it. Each previous campaign keeps its existing send, schedule, recipients and history. New campaigns need only a name. Inside the campaign, choose **Add message** for each separate sender, audience, SMS and schedule. Approving, pausing or cancelling applies to that message alone.

## Recovery after a failed first deployment

Laravel Cloud can finish migrations and create an owner before a startup check fails. A regular deployment leaves that password unchanged. If it has been exposed, set a fresh temporary password in the private environment settings and keep the original bootstrap email. For one deployment only, replace the owner command with the following.

    php artisan lala:bootstrap-owner --rotate-password --no-interaction

This creates the owner if none exists. For an existing installation it only rotates the password when there is a single platform owner who is active and whose email matches. A change invalidates that owner's database sessions, API tokens and password reset links. MFA stays enabled. Save the new credentials privately, verify sign-in, then remove the bootstrap settings and the entire owner command. Keep the migration command.

For the PHP 8.6 session handler error on older builds, deploy the current main branch with its committed Composer lock file. Laravel 13.46 includes the session ID methods required by PHP 8.6. Confirm the deployment uses the new commit and the Composer install step. Keep the /up probe enabled.

## Sign-in timeout (HTTP 504)

The login page can load from static files even when Laravel is waiting on a service. The startup check at `/up` skips maintenance and session checks. A 504 does not tell you whether the password was accepted.

1. In **Environment**, keep `APP_MAINTENANCE_STORE=database`, `SESSION_DRIVER=database`, `APP_MAINTENANCE_DRIVER=cache` and `QUEUE_CONNECTION=redis`. Deploy the latest `main` commit. Laravel's rate limiter uses the shared PostgreSQL cache table even when the general `CACHE_STORE` is Redis. The existing migrations create the cache and session tables.
2. Reload the page before retrying sign-in. If the session request timed out, the browser did not submit the password. If the sign-in request timed out, reloading checks for an existing session.
3. In **Commands**, run `php artisan lala:check` once. It checks database connectivity, session reads, maintenance status, a temporary rate limit counter, and Redis separately. It prints status and timing without connection strings. A failed check gives the command a nonzero exit code. Keep it out of the deploy commands.
4. Look for `OK Rate limits (database)`. If the command still shows `Rate limits (redis)`, verify the deployed revision and that any cached configuration was rebuilt with that revision. When only Redis fails, try signing in. The console works separately from the queue. While Redis is unavailable, `/ready` returns 503 with `"redis":false` when the database checks succeed.
5. If the database fails, check the attached PostgreSQL instance first. If the database works but sessions or rate limits fail, check `php artisan migrate:status` and the effective drivers shown by the command. If all checks pass, inspect **Monitoring** for the time, path and status of `GET /csrf`, `POST /login` and `GET /console/me`. Keep request bodies, cookies and tokens private.

### Redis recovery

Check the private Redis-compatible resource in the same Laravel Cloud environment. Verify that it is running and attached. Check for stale custom `REDIS_URL` or `REDIS_HOST` values overriding the managed connection. For authentication or TLS errors, verify the managed credentials and TLS settings. Keep certificate verification enabled. After correcting the connection, deploy and run `php artisan lala:check` again. Confirm `OK Redis`, a 200 response at `/ready`, and an active `php artisan horizon:status` before relying on background delivery. If the default cache uses Redis, scheduler locks also depend on it.

## Common issues

| Symptom | What to check |
|---|---|
| Framework missing at repository root | Select the detected `/backend` application directory. |
| Home page shows only JSON | Check the deployed commit contains `backend/public/index.html` and its assets. Redeploy the latest main branch. |
| npm cannot find package.json | The PHP application already includes the dashboard. Use the Composer build command above. |
| Database migration or connection fails | Use PostgreSQL 17, check the attached database and verify Cloud connection values. Avoid reset or fresh migrations. |
| Redis connection fails | Confirm a Redis-compatible service is connected and its managed credentials are present. |
| Owner command fails | Check both temporary variables and email uniqueness. Do not send passwords or database URLs with error reports. |

For future dashboard changes, run `cd web && npm ci && npm run build && cp -R dist/. ../backend/public/` from the repository root and commit the updated public files with the source. Review obsolete hashed assets before removing them. For backup and recovery, see [operations](DEPLOYMENT.md).
