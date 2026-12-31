# Install and update

## Server (Laravel Cloud)

- Application directory `/backend`, PHP 8.3 or newer, PostgreSQL. Redis is not needed.
- Build command: `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`
- Deploy command: `php artisan migrate --force`
- Keep `SESSION_DRIVER=database` and `CACHE_STORE=database`.
- Turn hibernation off. Connected phones contact the server every few seconds.
- First owner: set `LALA_BOOTSTRAP_EMAIL` and `LALA_BOOTSTRAP_PASSWORD`, run `php artisan lala:bootstrap-owner --no-interaction` once, then remove both.
- `/up` and `/ready` should answer 200. `php artisan lala:check` checks the database, sessions and rate limits.

Back up the database before updating from the first version. The update adds tables, copies contact groups into number groups and gives every tenant a phone login. It deletes nothing. Phones with the old pilot app must install the new one.

## Phone app

Raise `versionCode` and `versionName` in `android/app/build.gradle.kts` and push to `main`. The **Release the phone app** job builds the app, signs it and saves it as `backend/public/lalasms.apk`, which is what `/app` downloads. Phones with an older version then show **Download update**.

The job needs one GitHub secret, `LALASMS_STAMP`: the key's password, a colon, and `lalasms.jks` as base64. Run the job by hand to check that the secret is right. GitHub never shows a saved secret again, so keep a backup of the key and its password. Android only accepts an update signed with the same key. Never commit the key.

On each phone the app asks for three things: default SMS app, permissions, and running in the background. On Android 13 and newer, apps installed from a file may first need **App info → three dots → Allow restricted settings**.
