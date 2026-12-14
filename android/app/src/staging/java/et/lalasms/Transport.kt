package et.lalasms

import android.Manifest
import android.app.*
import android.app.role.RoleManager
import android.content.*
import android.database.sqlite.*
import android.net.Uri
import android.os.Build
import android.provider.Telephony
import android.telephony.*
import java.util.UUID
import java.util.concurrent.Executors
import org.json.JSONObject

val serial = Executors.newSingleThreadExecutor()

fun Context.holdsRole() = getSystemService(RoleManager::class.java).isRoleHeld(RoleManager.ROLE_SMS)

fun Context.allowed(permission: String) =
    checkSelfPermission(permission) == android.content.pm.PackageManager.PERMISSION_GRANTED

fun Context.smsPrefs() = getSharedPreferences("local_sms", Context.MODE_PRIVATE)

fun Context.ready() =
    holdsRole() &&
        allowed(Manifest.permission.SEND_SMS) &&
        allowed(Manifest.permission.READ_PHONE_STATE) &&
        allowed(Manifest.permission.READ_SMS) &&
        allowed(Manifest.permission.RECEIVE_SMS)

@Suppress("DEPRECATION")
fun Context.manager(sub: Int): SmsManager {
    check(ready() && getSystemService(SubscriptionManager::class.java).isActiveSubscriptionId(sub))
    return if (Build.VERSION.SDK_INT >= 31)
        getSystemService(SmsManager::class.java).createForSubscriptionId(sub)
    else SmsManager.getSmsManagerForSubscriptionId(sub)
}

class Parts(val context: Context) : SQLiteOpenHelper(context, "segments.db", null, 1) {
    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL(
            """CREATE TABLE parts(
            attempt TEXT, idx INTEGER, uri TEXT, stamp INTEGER, server TEXT,
            sent INTEGER, modem INTEGER, delivery INTEGER, uploaded INTEGER DEFAULT 0,
            PRIMARY KEY(attempt,idx))"""
        )
    }

    override fun onUpgrade(db: SQLiteDatabase, old: Int, new: Int) = Unit

    fun prepare(id: String, count: Int, uri: Uri, server: String?) {
        with(writableDatabase) {
            beginTransaction()
            try {
                repeat(count) {
                    execSQL(
                        "INSERT INTO parts(attempt,idx,uri,stamp,server) VALUES(?,?,?,?,?)",
                        arrayOf<Any?>(id, it, uri.toString(), System.currentTimeMillis(), server),
                    )
                }
                setTransactionSuccessful()
            } finally {
                endTransaction()
            }
        }
    }

    fun record(id: String, index: Int, delivery: Boolean, code: Int, error: Int?) {
        val column = if (delivery) "delivery" else "sent"
        val values =
            ContentValues().apply {
                put(column, code)
                if (!delivery) put("modem", error)
                put("uploaded", 0)
            }
        val guard =
            if (delivery) "(delivery IS NULL OR delivery BETWEEN 32 AND 63)" else "sent IS NULL"
        if (
            writableDatabase.update(
                "parts",
                values,
                "attempt=? AND idx=? AND $guard",
                arrayOf(id, index.toString()),
            ) > 0
        )
            reconcile(id)
    }

    fun reconcile(id: String) {
        val parts = mutableListOf<Segment>()
        var address = ""
        var stale = false
        readableDatabase
            .rawQuery("SELECT uri,stamp,sent,delivery FROM parts WHERE attempt=?", arrayOf(id))
            .use {
                while (it.moveToNext()) {
                    address = it.getString(0)
                    stale = System.currentTimeMillis() - it.getLong(1) > 300000
                    parts.add(
                        Segment(
                            if (it.isNull(2)) null else it.getInt(2) == Activity.RESULT_OK,
                            if (it.isNull(3)) null
                            else
                                when (it.getInt(3)) {
                                    0 -> true
                                    in 64..127 -> false
                                    else -> null
                                },
                        )
                    )
                }
            }
        if (parts.isEmpty() || !context.holdsRole()) return
        val state = aggregate(parts, stale)
        val fields =
            ContentValues().apply {
                put(
                    "type",
                    when (state) {
                        Outcome.FAILED -> 5
                        Outcome.PENDING,
                        Outcome.PARTIAL,
                        Outcome.UNCONFIRMED -> 4
                        else -> 2
                    },
                )
                put(
                    "status",
                    when (state) {
                        Outcome.DELIVERED -> 0
                        Outcome.DELIVERY_FAILED -> 64
                        else -> -1
                    },
                )
            }
        context.contentResolver.update(Uri.parse(address), fields, null, null)
    }

    fun submitted(id: String): Boolean? {
        readableDatabase
            .rawQuery(
                "SELECT count(*),count(sent),sum(CASE WHEN sent=-1 THEN 1 ELSE 0 END) FROM parts WHERE attempt=?",
                arrayOf(id),
            )
            .use {
                check(it.moveToFirst() && it.getInt(0) > 0)
                if (it.getInt(1) > it.getInt(2)) return false
                return if (it.getInt(0) == it.getInt(2)) true else null
            }
    }

    fun history() = buildList {
        readableDatabase
            .rawQuery(
                "SELECT attempt,idx,sent,delivery,modem,stamp FROM parts ORDER BY stamp DESC,idx LIMIT 100",
                null,
            )
            .use {
                while (it.moveToNext()) {
                    val result =
                        when {
                            it.isNull(2) ->
                                if (System.currentTimeMillis() - it.getLong(5) > 300000)
                                    "Unconfirmed"
                                else "Pending"
                            it.getInt(2) == -1 -> "Sent"
                            else ->
                                when (it.getInt(2)) {
                                    2 -> "Radio off"
                                    4 -> "No service"
                                    5 -> "Limit reached"
                                    else -> "Failed (${it.getInt(2)})"
                                }
                        }
                    val receipt =
                        when {
                            it.isNull(3) -> "No receipt"
                            it.getInt(3) == 0 -> "Delivered"
                            it.getInt(3) >= 64 -> "Delivery failed"
                            else -> "Receipt ${it.getInt(3)}"
                        }
                    add("${it.getString(0).take(8)} · Part ${it.getInt(1)+1} · $result · $receipt")
                }
            }
    }

    fun upload(sync: Sync) {
        readableDatabase
            .rawQuery(
                "SELECT attempt,idx,sent,delivery,modem FROM parts WHERE server=? AND uploaded=0 AND (sent IS NOT NULL OR delivery IS NOT NULL) LIMIT 50",
                arrayOf(sync.prefs.getString("host", "")!!),
            )
            .use {
                while (it.moveToNext()) {
                    val id = it.getString(0)
                    val idx = it.getInt(1)
                    val body = JSONObject().put("attempt", id).put("index", idx)
                    listOf("sent", "delivery", "modem").forEachIndexed { n, key ->
                        if (!it.isNull(2 + n)) body.put(key, it.getInt(2 + n))
                    }
                    sync.authorized("pilot/result", body)
                    writableDatabase.execSQL(
                        "UPDATE parts SET uploaded=1 WHERE attempt=? AND idx=? AND sent IS ? AND delivery IS ?",
                        arrayOf(id, idx, body.opt("sent"), body.opt("delivery")),
                    )
                }
            }
    }
}

fun Context.submitSms(
    to: String,
    body: String,
    sub: Int,
    job: JSONObject? = null,
    canSend: () -> Boolean = { true },
): String {
    require(Regex("\\+?[0-9]{3,15}").matches(to) && body.isNotBlank() && body.length <= 1600)
    val sms = manager(sub)
    val texts = sms.divideMessage(body)
    require(texts.isNotEmpty())
    val sync = Sync(this)
    if (job != null) {
        check(
            !pendingStop() &&
                !smsPrefs().getBoolean("stopReview", false) &&
                !sync.prefs.getBoolean("pause", true) &&
                job.getInt("subscription") == sub &&
                job.getString("phone") == to &&
                job.getString("body") == body &&
                texts.size == job.getInt("segments")
        )
    }
    check(canSend())
    val started = android.os.SystemClock.elapsedRealtime()
    val id =
        job?.let { sync.authorized("pilot/claim", it).getString("attempt_id") }
            ?: UUID.randomUUID().toString()
    val uri =
        checkNotNull(
            contentResolver.insert(
                Telephony.Sms.Outbox.CONTENT_URI,
                ContentValues().apply {
                    put("address", to)
                    put("body", body)
                    put("sub_id", sub)
                    put("read", 1)
                    put("date", System.currentTimeMillis())
                    put("thread_id", Telephony.Threads.getOrCreateThreadId(this@submitSms, to))
                },
            )
        )
    Parts(this).use {
        it.prepare(
            id,
            texts.size,
            uri,
            if (job != null) sync.prefs.getString("host", null) else null,
        )
    }
    fun callbacks(kind: String) =
        ArrayList(
            texts.indices.map { index ->
                val intent =
                    Intent(this, PartReceiver::class.java)
                        .setData(Uri.parse("lala://$kind/$id/$index"))
                PendingIntent.getBroadcast(
                    this,
                    0,
                    intent,
                    if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0,
                )
            }
        )
    val sent = callbacks("sent")
    val delivered = if (smsPrefs().getBoolean("receipts", true)) callbacks("delivery") else null
    check(
        android.os.SystemClock.elapsedRealtime() - started < 30000 &&
            canSend() &&
            ready() &&
            (job == null || !sync.prefs.getBoolean("pause", true))
    )
    if (texts.size == 1) sms.sendTextMessage(to, null, body, sent[0], delivered?.get(0))
    else sms.sendMultipartTextMessage(to, null, texts, sent, delivered)
    return id
}

class PartReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val uri = intent.data ?: return
        val delivery = uri.host == "delivery"
        val result =
            if (delivery) {
                val bytes = intent.getByteArrayExtra("pdu") ?: return
                if (intent.getStringExtra("format") != "3gpp") return
                val report = SmsMessage.createFromPdu(bytes, "3gpp") ?: return
                if (!report.isStatusReportMessage || report.status !in 0..127) return
                report.status
            } else resultCode
        val pending = goAsync()
        serial.execute {
            try {
                Parts(context).use {
                    it.record(
                        uri.pathSegments[0],
                        uri.pathSegments[1].toInt(),
                        delivery,
                        result,
                        if (intent.hasExtra("errorCode")) intent.getIntExtra("errorCode", 0)
                        else null,
                    )
                    if (
                        it.readableDatabase
                            .rawQuery(
                                "SELECT 1 FROM parts WHERE attempt=? AND server IS NOT NULL LIMIT 1",
                                arrayOf(uri.pathSegments[0]),
                            )
                            .use { c -> c.moveToFirst() }
                    )
                        context.requestUpload()
                }
            } catch (_: Exception) {
                context.warn("Review SMS status on this phone")
            } finally {
                pending.finish()
            }
        }
    }
}
