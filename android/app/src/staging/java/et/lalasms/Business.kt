package et.lalasms

import android.content.Context
import android.net.Uri
import android.telephony.PhoneNumberUtils
import androidx.work.*
import java.util.UUID
import org.json.JSONObject

// Only use the local outgoing provider record to match an approved phone job.
// Never query the rest of the inbox for upload, or transmit an unmatched sender.
fun Context.linkedAttempt(phone: String, sub: Int, date: Long): String? {
    val host = Sync(this).prefs.getString("host", null) ?: return null
    val normal = PhoneNumberUtils.formatNumberToE164(phone, "ET") ?: return null
    if (sub < 0 || !holdsRole()) return null
    Parts(this).use { db ->
        db.readableDatabase
            .rawQuery(
                "SELECT attempt,uri FROM parts WHERE idx=0 AND server=? AND stamp<=? ORDER BY stamp DESC LIMIT 500",
                arrayOf(host, date.toString()),
            )
            .use { cursor ->
                while (cursor.moveToNext()) {
                    contentResolver
                        .query(
                            Uri.parse(cursor.getString(1)),
                            arrayOf("address", "sub_id", "type"),
                            null,
                            null,
                            null,
                        )
                        ?.use {
                            if (
                                it.moveToFirst() &&
                                    it.getInt(1) == sub &&
                                    it.getInt(2) != 1 &&
                                    it.getString(0) == normal
                            )
                                return cursor.getString(0)
                        }
                }
            }
    }
    return null
}

fun Context.pauseForStop(phone: String, sub: Int) {
    val sync = Sync(this)
    sync.prefs.edit().putBoolean("pause", true).commit()
    val attempt = linkedAttempt(phone, sub, System.currentTimeMillis())
    if (attempt == null) {
        smsPrefs().edit().putBoolean("stopReview", true).commit()
        return
    }
    smsPrefs().edit().putBoolean("stop:$attempt", true).commit()
    requestUpload()
}

fun Context.pendingStop() = smsPrefs().all.keys.any { it.startsWith("stop:") }

fun Context.syncStops(sync: Sync) {
    for (key in smsPrefs().all.keys.filter { it.startsWith("stop:") }) {
        sync.authorized("pilot/stop", JSONObject().put("attempt", key.substringAfter(':')))
        smsPrefs().edit().remove(key).commit()
    }
}

fun Context.shareReply(id: Long, phone: String, sub: Int, date: Long, body: String) {
    check(
        body.isNotBlank() &&
            body.length <= 1600 &&
            !Regex(
                    """(?i)\b(otp|pin|password|passcode|bank|verification|account|code)\b|\p{N}{4,}"""
                )
                .containsMatchIn(body)
    )
    val attempt = checkNotNull(linkedAttempt(phone, sub, date))
    val event = UUID.nameUUIDFromBytes("$id/$date/$attempt".toByteArray())
    Sync(this)
        .authorized(
            "pilot/reply",
            JSONObject()
                .put("attempt", attempt)
                .put("external_id", event.toString())
                .put("body", body),
        )
}

fun Context.requestUpload() {
    WorkManager.getInstance(this)
        .enqueueUniqueWork(
            "send-results",
            ExistingWorkPolicy.APPEND_OR_REPLACE,
            OneTimeWorkRequestBuilder<Upload>()
                .setConstraints(
                    Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
                )
                .build(),
        )
}
