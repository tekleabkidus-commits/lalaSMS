package et.lalasms

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.Service
import android.content.BroadcastReceiver
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.os.IBinder
import android.provider.Telephony
import android.telephony.SubscriptionManager
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf

data class Chat(val address: String, val last: String, val date: Long, val unread: Int)

data class Message(val id: Long, val body: String, val date: Long, val mine: Boolean, val state: String, val sub: Int)

private fun same(a: String) = a.filter { it.isDigit() }.takeLast(9).ifEmpty { a.lowercase() }

/** Newest conversations first. */
fun Context.chats(): List<Chat> {
    val found = LinkedHashMap<String, Chat>()
    contentResolver.query(Telephony.Sms.CONTENT_URI, arrayOf("address", "body", "date", "read", "type"), "type!=3", null, "date DESC LIMIT 3000")?.use {
        while (it.moveToNext()) {
            val address = it.getString(0) ?: continue
            val unread = if (it.getInt(4) == 1 && it.getInt(3) == 0) 1 else 0
            val old = found[same(address)]
            found[same(address)] = old?.copy(unread = old.unread + unread) ?: Chat(address, it.getString(1).orEmpty(), it.getLong(2), unread)
        }
    }
    return found.values.toList()
}

fun Context.messages(address: String): List<Message> {
    val thread = Telephony.Threads.getOrCreateThreadId(this, address)
    return contentResolver.query(Telephony.Sms.CONTENT_URI, arrayOf("_id", "body", "date", "type", "sub_id"), "thread_id=? AND type!=3", arrayOf("$thread"), "date DESC LIMIT 500")?.use {
        buildList {
            while (it.moveToNext()) {
                val type = it.getInt(3)
                add(Message(it.getLong(0), it.getString(1).orEmpty(), it.getLong(2), type != 1, when (type) { 4, 6 -> "Sending"; 5 -> "Not sent"; else -> "" }, it.getInt(4)))
            }
        }
    }.orEmpty()
}

fun Context.markRead(address: String) {
    if (!isDefaultSmsApp()) return
    val thread = Telephony.Threads.getOrCreateThreadId(this, address)
    contentResolver.update(Telephony.Sms.CONTENT_URI, ContentValues().apply { put("read", 1); put("seen", 1) }, "thread_id=? AND read=0", arrayOf("$thread"))
    getSystemService(NotificationManager::class.java).cancel(address, 2)
}

fun Context.deleteChat(address: String) {
    contentResolver.delete(Telephony.Sms.CONTENT_URI, "thread_id=?", arrayOf("${Telephony.Threads.getOrCreateThreadId(this, address)}"))
}

fun Context.notifyMessage(title: String, text: String, chat: String?) {
    val nm = getSystemService(NotificationManager::class.java)
    nm.createNotificationChannel(NotificationChannel("messages", "Messages", NotificationManager.IMPORTANCE_HIGH))
    nm.notify(
        chat ?: "app", 2,
        Notification.Builder(this, "messages").setSmallIcon(R.drawable.delivered_notification).setContentTitle(title).setContentText(text)
            .setStyle(Notification.BigTextStyle().bigText(text)).setAutoCancel(true).setContentIntent(openApp(chat))
            .setVisibility(Notification.VISIBILITY_PRIVATE).build(),
    )
}

class SmsReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_DELIVER_ACTION) return
        val pending = goAsync()
        disk.execute {
            try {
                val parts = Telephony.Sms.Intents.getMessagesFromIntent(intent).orEmpty().filterNotNull()
                val from = parts.firstOrNull()?.displayOriginatingAddress ?: return@execute
                val body = parts.joinToString("") { it.displayMessageBody.orEmpty() }
                context.contentResolver.insert(
                    Telephony.Sms.Inbox.CONTENT_URI,
                    ContentValues().apply {
                        put("address", from); put("body", body); put("read", 0); put("seen", 0)
                        put("date", System.currentTimeMillis()); put("date_sent", parts[0].timestampMillis)
                        put("sub_id", intent.getIntExtra(SubscriptionManager.EXTRA_SUBSCRIPTION_INDEX, intent.getIntExtra("subscription", -1)))
                        put("thread_id", Telephony.Threads.getOrCreateThreadId(context, from))
                    },
                )
                context.notifyMessage(from, body, from)
                if (Rules.isStop(body) && Api(context).connected) StopReport.send(context, from)
            } finally {
                pending.finish()
            }
        }
    }
}

/** Tells the back office that someone asked not to be texted again. Waits for internet if needed. */
class StopReport(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    companion object {
        fun send(context: Context, phone: String) {
            WorkManager.getInstance(context).enqueue(
                OneTimeWorkRequestBuilder<StopReport>().setInputData(workDataOf("phone" to phone))
                    .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()).build()
            )
        }
    }

    override suspend fun doWork(): Result =
        try {
            kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { Api(applicationContext).stop(inputData.getString("phone")!!) }
            Result.success()
        } catch (e: Refused) {
            if (e.status in 400..499) Result.failure() else Result.retry()
        } catch (_: Exception) {
            Result.retry()
        }
}

class MmsReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        context.warn("Someone sent a picture message. LalaSMS shows text messages only.")
    }
}

/** "Reply with a message" on an incoming call. */
class CallReplyService : Service() {
    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val to = intent?.data?.schemeSpecificPart
        val body = intent?.getStringExtra(Intent.EXTRA_TEXT)
        disk.execute {
            if (!to.isNullOrBlank() && !body.isNullOrBlank())
                runCatching { sendChat(to, body, SubscriptionManager.getDefaultSmsSubscriptionId()) }.onFailure { warn("Your reply was not sent") }
            stopSelf(startId)
        }
        return START_NOT_STICKY
    }
}
