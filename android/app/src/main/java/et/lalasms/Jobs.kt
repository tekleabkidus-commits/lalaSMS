package et.lalasms

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import android.os.SystemClock

data class Job(val id: Long, val lease: String, val sub: Int, val phone: String, val body: String, val received: Long)

/**
 * The texts this phone holds. Written to disk before anything is sent, so a crash or
 * restart can never send the same text twice.
 *
 * queued -> sending -> done (reported to the server, then removed)
 * queued -> released (handed back to the server unsent, then removed)
 */
class Jobs private constructor(context: Context) : SQLiteOpenHelper(context, "jobs.db", null, 1) {
    companion object {
        @Volatile private var one: Jobs? = null

        operator fun invoke(context: Context): Jobs = one ?: synchronized(this) { one ?: Jobs(context.applicationContext).also { one = it } }
    }

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL(
            """CREATE TABLE jobs(id INTEGER, lease TEXT, sub INTEGER, phone TEXT, body TEXT, state TEXT, received INTEGER, started INTEGER,
            parts INTEGER DEFAULT 1, answered INTEGER DEFAULT 0, ok INTEGER DEFAULT 0, bad INTEGER DEFAULT 0, result TEXT, code INTEGER, modem INTEGER, PRIMARY KEY(id,lease))"""
        )
        db.execSQL("CREATE INDEX by_state ON jobs(state,sub)")
        db.execSQL("CREATE TABLE log(sub INTEGER, time INTEGER)")
        db.execSQL("CREATE INDEX by_time ON log(time)")
    }

    override fun onUpgrade(db: SQLiteDatabase, old: Int, new: Int) = Unit

    private fun change(sql: String, vararg args: Any?): Int =
        writableDatabase.compileStatement(sql).use { s ->
            args.forEachIndexed { i, a ->
                when (a) {
                    null -> s.bindNull(i + 1)
                    is Number -> s.bindLong(i + 1, a.toLong())
                    else -> s.bindString(i + 1, a.toString())
                }
            }
            s.executeUpdateDelete()
        }

    private fun number(sql: String, vararg args: Any) =
        readableDatabase.rawQuery(sql, args.map(Any::toString).toTypedArray()).use { if (it.moveToFirst()) it.getInt(0) else 0 }

    fun clear() {
        change("DELETE FROM jobs")
    }

    /** After the app starts again: nothing that was waiting may go out late, because another phone may have it by now. */
    fun recover() {
        change("UPDATE jobs SET state='released' WHERE state='queued'")
        // A restart of the phone resets this clock. Results from before it will never come.
        change("UPDATE jobs SET state='done', result='unknown' WHERE state='sending' AND started>?", SystemClock.elapsedRealtime())
        change("DELETE FROM log WHERE time<?", System.currentTimeMillis() - 172_800_000)
    }

    fun add(job: Job) {
        writableDatabase.insertWithOnConflict(
            "jobs", null,
            ContentValues().apply {
                put("id", job.id); put("lease", job.lease); put("sub", job.sub); put("phone", job.phone)
                put("body", job.body); put("received", job.received); put("state", "queued")
            },
            SQLiteDatabase.CONFLICT_IGNORE,
        )
    }

    fun next(sub: Int): Job? =
        readableDatabase.rawQuery("SELECT id,lease,sub,phone,body,received FROM jobs WHERE state='queued' AND sub=? ORDER BY received,id LIMIT 1", arrayOf("$sub")).use {
            if (it.moveToFirst()) Job(it.getLong(0), it.getString(1), it.getInt(2), it.getString(3), it.getString(4), it.getLong(5)) else null
        }

    /** True only for the one caller allowed to send this text. */
    fun start(job: Job, parts: Int) =
        change("UPDATE jobs SET state='sending', started=?, parts=? WHERE id=? AND lease=? AND state='queued'", SystemClock.elapsedRealtime(), parts, job.id, job.lease) == 1

    fun release(where: String = "1", vararg args: Any) = change("UPDATE jobs SET state='released' WHERE state='queued' AND $where", *args)

    fun answer(id: Long, lease: String, part: Int, code: Int, modem: Int?) {
        val db = writableDatabase
        db.beginTransaction()
        try {
            val bit = 1L shl part
            val good = code == android.app.Activity.RESULT_OK
            val changed =
                change(
                    "UPDATE jobs SET answered=answered|?, ok=ok+?, bad=bad+?, code=coalesce(?,code), modem=coalesce(?,modem) WHERE id=? AND lease=? AND state IN ('sending','done') AND answered&?=0",
                    bit, if (good) 1 else 0, if (good) 0 else 1, if (good) null else code, if (good) null else modem, id, lease, bit,
                )
            if (changed == 1) {
                db.rawQuery("SELECT parts,ok,bad,sub FROM jobs WHERE id=? AND lease=?", arrayOf("$id", lease)).use {
                    it.moveToFirst()
                    val result = Rules.outcome(it.getInt(0), it.getInt(1), it.getInt(2))
                    if (result != null) {
                        change("UPDATE jobs SET state='done', result=? WHERE id=? AND lease=?", result, id, lease)
                        if (result == "sent") change("INSERT INTO log VALUES(?,?)", it.getInt(3), System.currentTimeMillis())
                    }
                }
            }
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
    }

    /** The send call itself was refused, so nothing left the phone. */
    fun refused(job: Job, code: Int) = change("UPDATE jobs SET state='done', result='failed', code=? WHERE id=? AND lease=?", code, job.id, job.lease)

    fun giveUpWaiting() =
        change("UPDATE jobs SET state='done', result=CASE WHEN ok+bad>0 THEN 'partial' ELSE 'unknown' END WHERE state='sending' AND started<?", SystemClock.elapsedRealtime() - Rules.NO_ANSWER)

    fun inFlight(sub: Int) = number("SELECT count(*) FROM jobs WHERE state='sending' AND sub=?", sub)

    fun waiting() = number("SELECT count(*) FROM jobs WHERE state IN ('queued','sending')")

    data class Report(val id: Long, val lease: String, val result: String?, val code: Int?, val modem: Int?)

    fun reports(state: String, limit: Int): List<Report> =
        readableDatabase.rawQuery("SELECT id,lease,result,code,modem FROM jobs WHERE state=? LIMIT $limit", arrayOf(state)).use {
            buildList {
                while (it.moveToNext()) add(Report(it.getLong(0), it.getString(1), it.getString(2), if (it.isNull(3)) null else it.getInt(3), if (it.isNull(4)) null else it.getInt(4)))
            }
        }

    /** The server has these now. A result that improved in the meantime stays for the next report. */
    fun reported(list: List<Report>) = list.forEach { change("DELETE FROM jobs WHERE id=? AND lease=? AND state IN ('done','released') AND result IS ?", it.id, it.lease, it.result) }

    fun sentSince(time: Long, sub: Int) = number("SELECT count(*) FROM log WHERE time>=? AND sub=?", time, sub)
}
