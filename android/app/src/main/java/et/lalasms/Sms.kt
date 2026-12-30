package et.lalasms

import android.Manifest
import android.annotation.SuppressLint
import android.app.PendingIntent
import android.app.role.RoleManager
import android.content.BroadcastReceiver
import android.content.ContentUris
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Telephony
import android.telephony.SmsManager
import android.telephony.SubscriptionManager
import android.telephony.TelephonyManager
import java.util.concurrent.Executors

val disk = Executors.newSingleThreadExecutor()!!

fun Context.isDefaultSmsApp() = getSystemService(RoleManager::class.java).isRoleHeld(RoleManager.ROLE_SMS)

fun Context.allowed(permission: String) = checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED

val needed =
    buildList {
        add(Manifest.permission.SEND_SMS)
        add(Manifest.permission.RECEIVE_SMS)
        add(Manifest.permission.READ_SMS)
        add(Manifest.permission.READ_PHONE_STATE)
        add(Manifest.permission.READ_PHONE_NUMBERS)
        if (Build.VERSION.SDK_INT >= 33) add(Manifest.permission.POST_NOTIFICATIONS)
    }

fun Context.canSend() = allowed(Manifest.permission.SEND_SMS) && allowed(Manifest.permission.READ_PHONE_STATE)

data class SimInfo(val sub: Int, val slot: Int, val operator: String, val mccmnc: String, val phone: String?, val ready: Boolean, val signal: Int?)

@SuppressLint("MissingPermission", "HardwareIds")
fun Context.sims(): List<SimInfo> {
    if (!allowed(Manifest.permission.READ_PHONE_STATE)) return emptyList()
    val subs = getSystemService(SubscriptionManager::class.java)
    return subs.activeSubscriptionInfoList.orEmpty().map { s ->
        val tm = getSystemService(TelephonyManager::class.java).createForSubscriptionId(s.subscriptionId)
        val number = runCatching {
            if (Build.VERSION.SDK_INT >= 33) subs.getPhoneNumber(s.subscriptionId) else @Suppress("DEPRECATION") s.number
        }.getOrNull()
        SimInfo(
            s.subscriptionId, s.simSlotIndex, s.carrierName?.toString()?.ifBlank { null } ?: "Unknown network",
            s.mccString.orEmpty() + s.mncString.orEmpty(), number?.ifBlank { null },
            // A registered SIM knows which network it is on.
            tm.simState == TelephonyManager.SIM_STATE_READY && !tm.networkOperator.isNullOrBlank(),
            runCatching { tm.signalStrength?.level }.getOrNull(),
        )
    }.sortedBy { it.slot }
}

@Suppress("DEPRECATION")
fun Context.smsManager(sub: Int): SmsManager =
    if (Build.VERSION.SDK_INT >= 31) getSystemService(SmsManager::class.java).createForSubscriptionId(sub)
    else SmsManager.getSmsManagerForSubscriptionId(sub)

private fun Context.answers(kind: String, id: String, parts: Int) =
    ArrayList(
        List(parts) { part ->
            PendingIntent.getBroadcast(
                this, 0, Intent(this, SentReceiver::class.java).setData(Uri.parse("lala://$kind/$id/$part")),
                // Android adds the network's error code to this intent, so it has to be changeable.
                PendingIntent.FLAG_ONE_SHOT or if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0,
            )
        }
    )

/** One text of a send from the back office. */
fun Context.sendJob(job: Job, parts: ArrayList<String>) {
    smsManager(job.sub).sendMultipartTextMessage(job.phone, null, parts, answers("job", "${job.id}/${job.lease}", parts.size), null)
}

/** A normal message written on this phone, kept in the phone's own message history. */
fun Context.sendChat(to: String, body: String, sub: Int) {
    val sms = smsManager(sub)
    val parts = sms.divideMessage(body)
    val saved =
        if (!isDefaultSmsApp()) null // Android keeps the copy itself.
        else
            contentResolver.insert(
                Telephony.Sms.Outbox.CONTENT_URI,
                ContentValues().apply {
                    put("address", to); put("body", body); put("sub_id", sub); put("read", 1); put("seen", 1)
                    put("date", System.currentTimeMillis()); put("thread_id", Telephony.Threads.getOrCreateThreadId(this@sendChat, to))
                },
            )
    sms.sendMultipartTextMessage(to, null, parts, saved?.let { answers("chat", "${ContentUris.parseId(it)}/x", parts.size) }, null)
}

class SentReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val data = intent.data ?: return
        val (id, lease, part) = data.pathSegments
        val code = resultCode
        val modem = if (intent.hasExtra("errorCode")) intent.getIntExtra("errorCode", 0) else null
        val pending = goAsync()
        disk.execute {
            try {
                if (data.host == "job") Jobs(context).answer(id.toLong(), lease, part.toInt(), code, modem)
                else {
                    val failed = code != android.app.Activity.RESULT_OK
                    // Once a part has failed, a later good part does not hide it.
                    context.contentResolver.update(
                        ContentUris.withAppendedId(Telephony.Sms.CONTENT_URI, id.toLong()),
                        ContentValues().apply { put("type", if (failed) Telephony.Sms.MESSAGE_TYPE_FAILED else Telephony.Sms.MESSAGE_TYPE_SENT) },
                        "type!=${Telephony.Sms.MESSAGE_TYPE_FAILED}", null,
                    )
                }
            } finally {
                pending.finish()
            }
        }
    }
}
