package et.lalasms

import android.app.*
import android.content.*
import android.net.Uri
import android.os.Build
import android.provider.Telephony

fun Context.notifyMessage(thread: Int, message: Uri, text: String) {
    val nm = getSystemService(NotificationManager::class.java)
    nm.createNotificationChannel(
        NotificationChannel("messages", "Messages", NotificationManager.IMPORTANCE_HIGH)
    )
    fun action(name: String, mutable: Boolean): PendingIntent {
        val flags =
            when {
                !mutable -> PendingIntent.FLAG_IMMUTABLE
                Build.VERSION.SDK_INT >= 31 -> PendingIntent.FLAG_MUTABLE
                else -> 0
            }
        return PendingIntent.getBroadcast(
            this,
            thread,
            Intent(this, NotificationAction::class.java)
                .setData(message)
                .setAction(name)
                .putExtra("thread", thread),
            flags or PendingIntent.FLAG_ONE_SHOT,
        )
    }
    val open =
        PendingIntent.getActivity(
            this,
            thread,
            Intent(this, Messenger::class.java).putExtra("thread", thread),
            PendingIntent.FLAG_IMMUTABLE,
        )
    val reply =
        Notification.Action.Builder(null, "Reply", action("reply", true))
            .addRemoteInput(RemoteInput.Builder("body").setLabel("SMS reply").build())
    if (Build.VERSION.SDK_INT >= 31) reply.setAuthenticationRequired(true)
    nm.notify(
        thread,
        Notification.Builder(this, "messages")
            .setSmallIcon(R.drawable.delivered_notification)
            .setContentTitle("LalaSMS")
            .setContentText(text)
            .setContentIntent(open)
            .setAutoCancel(true)
            .setVisibility(Notification.VISIBILITY_PRIVATE)
            .addAction(
                Notification.Action.Builder(null, "Mark read", action("read", false)).build()
            )
            .addAction(reply.build())
            .build(),
    )
}

class NotificationAction : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (
            !context.ready() || context.getSystemService(KeyguardManager::class.java).isDeviceLocked
        )
            return
        val uri = intent.data ?: return
        val thread = intent.getIntExtra("thread", -1)
        if (uri.authority != "sms" || thread < 0) return
        val pending = goAsync()
        serial.execute {
            try {
                context.contentResolver
                    .query(uri, arrayOf("address", "sub_id", "thread_id", "type"), null, null, null)
                    ?.use {
                        check(it.moveToFirst() && it.getInt(2) == thread && it.getInt(3) == 1)
                        when (intent.action) {
                            "reply" -> {
                                val text =
                                    RemoteInput.getResultsFromIntent(intent)
                                        ?.getCharSequence("body")
                                        ?.toString() ?: return@execute
                                context.submitSms(it.getString(0), text, it.getInt(1))
                            }
                            "read" -> Unit
                            else -> return@execute
                        }
                        context.contentResolver.update(
                            Telephony.Sms.Inbox.CONTENT_URI,
                            ContentValues().apply {
                                put("read", 1)
                                put("seen", 1)
                            },
                            "thread_id=? AND _id<=?",
                            arrayOf(thread.toString(), ContentUris.parseId(uri).toString()),
                        )
                        context.getSystemService(NotificationManager::class.java).cancel(thread)
                    }
            } catch (_: Exception) {
                context.warn("Unable to confirm action. Review the conversation.")
            } finally {
                pending.finish()
            }
        }
    }
}
