# LalaSMS

One back office that sends SMS through many Android phones and their SIM cards. Every tenant has its own phones, numbers and reports.

## How it works

1. The platform owner creates a tenant under **Tenants**.
2. The tenant opens **Phones → Connect a phone**, installs the app on each phone from `/app` and signs in with the username and password shown there. A phone can only belong to one tenant.
3. The tenant opens **Send**, picks a group or pastes numbers, writes the message, chooses SIMs and taps Send.

The numbers are shared between the chosen SIMs. Phones collect small batches of work, so a phone or SIM that stops working simply stops getting any.

| What happens | What LalaSMS does |
|---|---|
| Phone goes offline | After 60 seconds it gets no more work and the other phones continue |
| No signal, no SIM, sending too fast | The text goes back in the queue without using up a try, and that SIM takes a break |
| The network refuses a text | Resent up to three times, on another SIM when there is one |
| Five refusals in a row on one SIM | That SIM takes a break of 1, 2, 4… up to 30 minutes, then is tried with one text |
| No answer about a text | Marked **Unconfirmed** and not resent by itself, because the person may have it |
| Nights | Sending continues unless the tenant chooses **Stop at night** |

Each SIM starts at 20 SMS a minute, speeds up while texts succeed and slows down after failures. **Sent** means the mobile network accepted the text.

## Parts

- `backend/` Laravel 13 and PostgreSQL. The engine is `app/Sending/Engine.php`. No queue, Redis or scheduler is needed.
- `web/` React back office. `npm run build && cp -R dist/. ../backend/public/` updates the copy Laravel serves.
- `android/` Kotlin app. `SendService.kt` sends in the background, `Jobs.kt` makes sure no text goes out twice.

Tables from the first version (campaigns, messages, ledger and others) are kept in the database but no longer used.

## Tests

```sh
cd backend && vendor/bin/phpunit          # simulated phones: failover, retries, tenants, 100,000 numbers
cd web && npm test && npm run e2e         # the whole flow in a browser
bash android/e2e.sh                       # the real app on an emulator against the real server
```

## Install and update

See [docs/INSTALL.md](docs/INSTALL.md).
