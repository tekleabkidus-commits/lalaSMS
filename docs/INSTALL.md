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

`cd android && ./gradlew :app:assembleRelease` makes an unsigned APK. Sign it with the private LalaSMS key and save it as `backend/public/lalasms.apk`, which is what `/app` downloads:

```sh
apksigner sign --ks lalasms.jks --out ../backend/public/lalasms.apk app/build/outputs/apk/release/app-release-unsigned.apk
```

Never commit the key. Android only accepts an update signed with the same key, so without it every phone would have to remove and reinstall the app. Raise `versionCode` for each release.

On each phone the app asks for three things: default SMS app, permissions, and running in the background. On Android 13 and newer, apps installed from a file may first need **App info → three dots → Allow restricted settings**.
