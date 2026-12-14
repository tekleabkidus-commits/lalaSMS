package et.lalasms

import android.Manifest
import android.app.Activity
import android.app.NotificationManager
import android.content.Context
import android.content.Intent
import android.content.res.Configuration
import android.net.Uri
import android.provider.Telephony
import android.telephony.PhoneNumberUtils
import android.telephony.SmsMessage
import org.json.JSONArray
import org.json.JSONObject

private val fields =
    arrayOf("_id", "address", "body", "sub_id", "date", "type", "read", "status", "thread_id")

fun Intent.initialRoute(): JSONObject {
    val result = JSONObject()
    if (action == Intent.ACTION_SEND || action == Intent.ACTION_SENDTO) {
        val recipient =
            if (action == Intent.ACTION_SENDTO)
                data?.schemeSpecificPart?.substringBefore('?').orEmpty()
            else ""
        val body =
            getStringExtra("sms_body")
                ?: getCharSequenceExtra(Intent.EXTRA_TEXT)?.toString()
                ?: data
                    ?.encodedSchemeSpecificPart
                    ?.substringAfter("?", "")
                    ?.split("&")
                    ?.firstOrNull { it.startsWith("body=") }
                    ?.let { Uri.decode(it.drop(5)) }
        result
            .put("external", true)
            .put("to", recipient.take(60))
            .put("body", body.orEmpty().take(1600))
    } else result.put("thread", getIntExtra("thread", -1))
    return result
}

fun encoding(body: String) =
    if (SmsMessage.calculateLength(body, false)[3] == SmsMessage.ENCODING_7BIT) "GSM-7"
    else "Unicode"

// Reconcile per-part callbacks without treating a successful hand-off as delivery.
private fun Parts.reports(since: Long): Map<Long, JSONObject> {
    val reports = mutableMapOf<Long, JSONObject>()
    readableDatabase
        .rawQuery(
            "SELECT uri,attempt,server,idx,sent,delivery,modem,stamp FROM parts WHERE stamp>=? ORDER BY stamp,attempt,idx",
            arrayOf(since.toString()),
        )
        .use { c ->
            while (c.moveToNext()) {
                val key = Uri.parse(c.getString(0)).lastPathSegment?.toLongOrNull() ?: continue
                if (c.getInt(3) == 0) {
                    reports[key] =
                        JSONObject()
                            .put("attempt", c.getString(1))
                            .put("business", !c.isNull(2))
                            .put("parts", JSONArray())
                            .put("stamp", c.getLong(7))
                }
                val part = JSONObject()
                listOf("sent", "delivery", "modem").forEachIndexed { i, k ->
                    if (!c.isNull(4 + i)) part.put(k, c.getInt(4 + i))
                }
                reports[key]?.getJSONArray("parts")?.put(part)
            }
        }
    for (report in reports.values) {
        val a = report.getJSONArray("parts")
        val parts = List(a.length()) { a.getJSONObject(it) }
        val segments =
            parts.map {
                Segment(
                    if (it.has("sent")) it.getInt("sent") == Activity.RESULT_OK else null,
                    when (it.optInt("delivery", -1)) {
                        0 -> true
                        in 64..127 -> false
                        else -> null
                    },
                )
            }
        val outcome =
            aggregate(segments, System.currentTimeMillis() - report.getLong("stamp") > 300000)
        report
            .put("state", outcome.name)
            .put(
                "retry",
                !report.getBoolean("business") &&
                    outcome == Outcome.FAILED &&
                    parts.all { it.optInt("sent") in listOf(2, 4) && !it.has("delivery") },
            )
    }
    return reports
}

private fun Context.messages(state: JSONObject, limit: Int, thread: Int) {
    val prefs = smsPrefs()
    val list = JSONArray()
    var oldest = Long.MAX_VALUE
    contentResolver
        .query(Telephony.Sms.CONTENT_URI, fields, null, null, "date DESC, _id DESC")
        ?.use { c ->
            while (c.moveToNext()) {
                if (c.position >= limit) {
                    state.put("more", true)
                    if (thread <= 0) break
                    if (c.getInt(8) != thread) continue
                }
                val id = c.getLong(0)
                val phone = c.getString(1).orEmpty()
                val type = c.getInt(5)
                val date = c.getLong(4)
                oldest = minOf(date, oldest)
                val row =
                    JSONObject()
                        .put("id", id)
                        .put("phone", phone)
                        .put("body", c.getString(2).orEmpty())
                        .put("sub", c.getInt(3))
                        .put("date", date)
                        .put("type", type)
                        .put("read", c.getInt(6) == 1)
                        .put("thread", c.getInt(8))
                        .put("star", prefs.getBoolean("star:$id", false))
                        .put(
                            "name",
                            prefs.getString("name:" + PhoneNumberUtils.stripSeparators(phone), ""),
                        )
                for (key in listOf("mute", "block", "archive")) row.put(
                    key,
                    prefs.getBoolean("$key:$phone", false),
                )
                row.put(
                    "state",
                    when (type) {
                        1 -> "RECEIVED"
                        3 -> "DRAFT"
                        5 -> "FAILED"
                        2 ->
                            when (c.getInt(7)) {
                                0 -> "DELIVERED"
                                64 -> "DELIVERY_FAILED"
                                else -> "SENT"
                            }
                        else -> "PENDING"
                    },
                )
                list.put(row)
            }
        } ?: error("SMS provider unavailable")
    val reports = Parts(this).use { it.reports(oldest) }
    for (i in 0 until list.length()) {
        val row = list.getJSONObject(i)
        val report = reports[row.getLong("id")] ?: continue
        if (
            row.getInt("type") in listOf(2, 4, 5) &&
                kotlin.math.abs(report.getLong("stamp") - row.getLong("date")) < 60000
        ) {
            report.keys().forEach { key -> row.put(key, report.get(key)) }
            row.put("encoding", encoding(row.getString("body")))
        }
    }
    state.put("rows", list)
}

fun Context.phoneState(limit: Int, thread: Int): JSONObject {
    val sync = Sync(this)
    val g = sync.prefs
    val p = smsPrefs()
    val data = sync.health()
    val sims = data.getJSONArray("sims")
    for (i in 0 until sims.length()) {
        val line = sims.getJSONObject(i)
        line.put("signal", sync.signal(line.getInt("subscription")))
    }
    val active = ready()
    val dark =
        resources.configuration.uiMode and Configuration.UI_MODE_NIGHT_MASK ==
            Configuration.UI_MODE_NIGHT_YES
    data
        .put("role", holdsRole())
        .put("ready", active)
        .put("phoneAccess", allowed(Manifest.permission.READ_PHONE_STATE))
        .put(
            "notifications",
            getSystemService(NotificationManager::class.java).areNotificationsEnabled(),
        )
        .put("dark", p.getBoolean("dark", dark))
        .put("preview", p.getBoolean("preview", false))
        .put("receipts", p.getBoolean("receipts", true))
        .put("sub", p.getInt("sub", -1))
        .put("pace", p.getInt("pace", 30).coerceIn(10, 120))
        .put("started", p.getBoolean("started", active))
        .put("stopReview", p.getBoolean("stopReview", false))
        .put("pending", pendingStop())
        .put("paired", g.contains("key"))
        .put("remote", g.getBoolean("remote", true))
        .put("name", g.getString("name", ""))
        .put("host", g.getString("host", ""))
        .put("notice", g.getString("notice", ""))
        .put("last", g.getString("last", ""))
        .put("lastAt", g.getLong("lastAt", 0))
        .put("rows", JSONArray())
    Journal(this).use {
        data.put("counts", JSONObject(it.counts())).put("recent", JSONArray(it.recent()))
    }
    if (active) {
        data.put("to", p.getString("to", "")).put("draft", p.getString("draft", ""))
        val legacy = listOfNotNull(p.getString("template", null))
        data.put(
            "templates",
            p.getString("templates", null)?.let { JSONArray(it) } ?: JSONArray(legacy),
        )
        messages(data, limit, thread)
    }
    return data
}
