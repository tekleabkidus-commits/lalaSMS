package et.lalasms

import android.app.*
import android.content.*
import android.provider.Telephony
import android.telephony.SubscriptionManager
import androidx.work.*
import java.util.concurrent.TimeUnit

fun Context.warn(text: String, id: Int = 1) {
    val nm = getSystemService(NotificationManager::class.java)
    nm.createNotificationChannel(
        NotificationChannel("messages", "Messages", NotificationManager.IMPORTANCE_HIGH)
    )
    val open =
        PendingIntent.getActivity(
            this,
            0,
            Intent(this, Messenger::class.java),
            PendingIntent.FLAG_IMMUTABLE,
        )
    nm.notify(
        id,
        Notification.Builder(this, "messages")
            .setSmallIcon(R.drawable.delivered_notification)
            .setContentTitle("LalaSMS")
            .setContentText(text)
            .setAutoCancel(true)
            .setContentIntent(open)
            .setVisibility(Notification.VISIBILITY_PRIVATE)
            .build(),
    )
}

class Incoming : BroadcastReceiver() {
    override fun onReceive(c: Context, i: Intent) {
        if (!c.holdsRole() || i.action != Telephony.Sms.Intents.SMS_DELIVER_ACTION) return
        val pending = goAsync()
        serial.execute {
            try {
                val parts = Telephony.Sms.Intents.getMessagesFromIntent(i)
                val first = parts.firstOrNull() ?: return@execute
                val sender = first.originatingAddress ?: "Unknown"
                val body = parts.joinToString("") { it.messageBody.orEmpty() }
                val sub =
                    i.getIntExtra(
                        SubscriptionManager.EXTRA_SUBSCRIPTION_INDEX,
                        i.getIntExtra("subscription", -1),
                    )
                val prefs = c.smsPrefs()
                if (body.trim().uppercase() in setOf("STOP", "UNSUBSCRIBE", "CANCEL", "አቁም")) {
                    runCatching { c.pauseForStop(sender, sub) }
                        .onFailure { prefs.edit().putBoolean("stopReview", true).commit() }
                }
                val seen =
                    c.contentResolver
                        .query(
                            Telephony.Sms.Inbox.CONTENT_URI,
                            arrayOf("_id"),
                            "address=? AND date_sent=? AND body=? AND sub_id=? AND date>?",
                            arrayOf(
                                sender,
                                first.timestampMillis.toString(),
                                body,
                                sub.toString(),
                                (System.currentTimeMillis() - 120000).toString(),
                            ),
                            null,
                        )
                        ?.use { it.moveToFirst() } == true
                if (seen) return@execute
                val thread = Telephony.Threads.getOrCreateThreadId(c, sender)
                val saved =
                    checkNotNull(
                        c.contentResolver.insert(
                            Telephony.Sms.Inbox.CONTENT_URI,
                            ContentValues().apply {
                                put("thread_id", thread)
                                put("address", sender)
                                put("body", body)
                                put("sub_id", sub)
                                put("date", System.currentTimeMillis())
                                put("date_sent", first.timestampMillis)
                                put("read", 0)
                                put("seen", 0)
                            },
                        )
                    )
                if (
                    !prefs.getBoolean("mute:$sender", false) &&
                        !prefs.getBoolean("block:$sender", false)
                )
                    c.notifyMessage(
                        thread.toInt(),
                        saved,
                        if (prefs.getBoolean("preview", false)) "$sender · ${body.take(90)}"
                        else "New text message",
                    )
            } catch (_: Exception) {
                c.warn("Incoming text could not be saved. Check storage and permissions.")
            } finally {
                pending.finish()
            }
        }
    }
}

class IncomingMms : BroadcastReceiver() {
    override fun onReceive(c: Context, i: Intent) {
        if (!c.holdsRole() || i.action != Telephony.Sms.Intents.WAP_PUSH_DELIVER_ACTION) return
        c.warn(
            "MMS received. This SMS pilot cannot retrieve media. Ask the sender to resend after switching apps."
        )
    }
}

class CallReply : Service() {
    override fun onBind(intent: Intent) = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        serial.execute {
            try {
                require(intent?.action == "android.intent.action.RESPOND_VIA_MESSAGE")
                val sub =
                    intent!!.getIntExtra(
                        SubscriptionManager.EXTRA_SUBSCRIPTION_INDEX,
                        SubscriptionManager.getDefaultSmsSubscriptionId(),
                    )
                submitSms(
                    intent.data!!.schemeSpecificPart,
                    intent.getStringExtra(Intent.EXTRA_TEXT)!!,
                    sub,
                )
            } catch (_: Exception) {
                warn("Unable to confirm the call reply. Check your outbox.")
            } finally {
                stopSelf(startId)
            }
        }
        return START_NOT_STICKY
    }
}

class RoleChange : BroadcastReceiver() {
    override fun onReceive(c: Context, i: Intent) {
        if (i.action == Telephony.Sms.Intents.ACTION_DEFAULT_SMS_PACKAGE_CHANGED && !c.holdsRole())
            Sync(c).prefs.edit().putBoolean("pause", true).apply()
    }
}

class Upload(c: Context, p: WorkerParameters) : Worker(c, p) {
    override fun doWork(): Result =
        runCatching {
                val sync = Sync(applicationContext)
                if (sync.prefs.contains("key")) {
                    applicationContext.syncStops(sync)
                    Parts(applicationContext).use { it.upload(sync) }
                }
                Result.success()
            }
            .getOrElse { Result.retry() }
}

fun Context.scheduleUploads() {
    WorkManager.getInstance(this)
        .enqueueUniquePeriodicWork(
            "pilot-results",
            ExistingPeriodicWorkPolicy.KEEP,
            PeriodicWorkRequestBuilder<Upload>(15, TimeUnit.MINUTES)
                .setConstraints(
                    Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
                )
                .build(),
        )
}
