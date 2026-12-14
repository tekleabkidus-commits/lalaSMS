# LalaSMS 0.3.0 phone pilot

**Use only an Android 10+ test handset with dedicated test SIMs.** Staging is debug signed and can send real, billable SMS. The default SMS role affects both SIMs in the current Android profile. Ordinary texts, notification replies and declined-call replies are local phone actions. They do not require Laravel approval. Device pause and the server allowlist control only business jobs.

**MMS is incomplete.** This build reports an incoming MMS notification but cannot retrieve or send media. You could miss MMS while it is the default. It cannot provide RCS. Back up your test phone before changing its default handler. Do not use this build for personal or production traffic.

## Phone setup

1. Build with JDK 21 and SDK 35 using `cd android && ./gradlew :app:assembleStaging`. Install the staging APK, package `et.lalasms.staging`. The other builds still monitor simulations.
2. Update Android System WebView or Chrome first. Open **Get started → Choose default SMS app**. To revisit setup, open **Settings → Default SMS app**. Android asks you to select LalaSMS Pilot. Check permissions including phone, SMS and notifications. Installer or OS policy may prevent grants. If permissions fail, change back to your previous messaging app in Android Settings.
3. Open **Messages** for local SMS. **New SMS** supports a contact picker, typed numbers, saved templates, Unicode segment preview and explicit SIM selection. In a conversation, tap a bubble for message actions or use the top menu to mute, archive or block. The confirmation button sends a real SMS. Only use opted-in test destinations.
4. **Reports** shows results for outgoing texts in the loaded history. The phone initially loads the newest 500 texts and the selected thread. Load older messages before exporting a wider period. The download button saves a CSV of totals without recipients or message bodies. Tap an entry for per-segment Android outcomes. A network receipt is optional and depends on the carrier. Only a successful 3GPP status zero on every submitted part counts as delivered. Delivery does not establish that a person read it. Check the provider outbox and part history after interruptions. Do not retry an uncertain result.

## Interface and privacy

The staging launcher uses the navy Delivered icon. Its offline interface lives in `android/app/src/staging/assets/ui/`. The application serves only bundled assets in WebView. It passes phone data through an origin-scoped message port. Kotlin checks permissions, manages the provider and invokes the selected SIM. Android draws the keyboard and system bars. No server connection is required to read or compose local messages.

**Settings → Appearance** selects light or dark mode. The interface is in English with support for displaying and composing Ethiopic text. The contact picker remembers chosen display names on this phone. Templates, drafts and preferences use private app storage. **Gateway** shows the last synchronization and device status. **Continue in monitor mode** skips the SMS role. The monitor can pair with a server without reading SMS history.

## Connect Laravel

Start with the repository README and a separate HTTPS test deployment. Back up existing databases before running migrations. Use `php artisan migrate` in backend and `npm ci && npm run build` in web. Serve the compiled web client with the Laravel origin. Run the scheduler and queue workers. Never point test suites at real accounts or data.

1. In the tenant portal, sign in as a tenant owner or administrator. Use **Devices → Enroll device**. In the phone's **Gateway → Device pairing** enter the trusted HTTPS server origin and one-time code. Discover SIMs and sync. Verify phone number, operator and slot. The platform owner verifies the tenant and operator approval in **SIM cards → Set policy**, then sets conservative quotas and a test balance. Approval automatically assigns the new SIM to its tenant. Keep personal SIMs out of this pilot.
2. Leave `SMS_PILOT='{}'` to disable business phone submissions. To enable one controlled pilot, set this in the test server's backend .env with the actual integer IDs and a consenting test number in international format. The example contains a fictional placeholder.

```dotenv
SMS_PILOT='{"tenant":1,"device":2,"recipients":["+12025550123"]}'
```

3. Refresh Laravel configuration and restart long-running processes after configuration changes. Resume the test device in both consoles. The local and server pauses are independent. Sync again.
4. Register a test contact and log consent. Choose **Campaigns → New campaign**, enter a name and select **Create campaign**. Choose **Add message**, select a sender, set recipients and text, optionally schedule, then **Save draft**. Repeat for each message. Approve each draft individually. In **Messages**, the tenant owner selects **Authorize SMS** for each intended queued message and types **SEND REAL SMS**. Each authorization lasts 24 hours. Cancel stale jobs and make a new approved draft if needed.
5. On the phone use **Campaigns → Refresh queue**. Under **Review individual jobs**, select an ID or enter one. Alternatively, review a batch of up to ten jobs from a campaign. Confirm the recipient, selected SIM, body and segments. The batch stays in the foreground, waits for successful submission of every part and pauses between messages. The slider sets minimum spacing from 10 to 120 seconds. Leaving the app stops further batch submissions. A click to stop cannot recall in-flight messages.
6. The server checks current approval, assignment, device health, limits, quiet hours, consent and suppression before authorizing a claim. A successful claim reserves test credit and prevents a duplicate claim. A network failure after claim can leave a reservation with no transmission. Reconcile these manually. The ledger does not show actual carrier charges.
7. Inspect **Attempts**, **SMS segments**, **Delivery events**, **Usage reports** and **Notifications**. Segment indexes in the server report start at zero. Android result -1 denotes sent. Delivery 0 denotes a successful receipt. WorkManager replays status uploads after connectivity returns. Use **Gateway → Sync now** for a manual upload.
8. Business retry drafts in the web console require every part to report radio off or no service with no delivery evidence. After five minutes, **Create retry draft** creates at most one draft for the original message. Approve and review it again. No automatic resend occurs. For a personal SMS with the same failure evidence, **Reports → Message details → Create retry draft** opens the local composer. Review the recipient and charges before submitting.

## Inbound privacy and recovery

Local history stays on the phone. Contacts and message bodies for reviewed jobs travel over authenticated HTTPS. Shared business replies are encrypted in the database and visible to tenant users with contacts access. Only share authorized business replies using **Share business reply** on an incoming text. Review the text manually. Pattern checks cannot reliably identify every private message. The app matches the latest recorded job on the same SIM and number within the last 500 local job records. This association can be ambiguous. Laravel accepts replies against jobs created in the last seven days. Avoid sharing when several campaigns use the same contact. The web **Business replies** page supports reply drafts and resolution.

Exact STOP, CANCEL, UNSUBSCRIBE and አቁም commands pause phone jobs. Matched opt-outs queue the attempt ID for server suppression without copying message content. An unmatched opt-out requires manual suppression before clearing the review warning. An offline phone cannot instantly notify other senders. Verify opt-out processing and server suppression before resuming. Device pairing is independent of the default role. Switching away from the role stops phone submissions but existing business result uploads may continue.

To end the pilot pause the device, reconcile outstanding attempts, cancel pending jobs, clear the server allowlist, revoke pairing and restore the previous Android default SMS app. Protect the device and application storage. This debug build is unsuitable for a public release.

## Outstanding work

Physical SIM and carrier validation, MMS transport and storage, full Amharic interface translation, larger inbox performance testing, encrypted user backups, push-triggered background job intake, fully automatic recovery and safe retries, additional business workflow automation, production signing and distribution review remain open. Confirm carrier terms, privacy requirements and Google Play eligibility before a public release.
