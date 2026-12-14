package et.lalasms

import android.content.Context
import org.json.JSONArray
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper

fun recovery(state: String) = if (state == "dispatching") "unconfirmed" else state

class Journal(context: Context, name: String = "gateway.db") : SQLiteOpenHelper(context, name, null, 1) {
    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("CREATE TABLE jobs(id TEXT PRIMARY KEY, state TEXT NOT NULL)")
        db.execSQL("CREATE TABLE activity(id INTEGER PRIMARY KEY, note TEXT NOT NULL)")
    }
    override fun onUpgrade(db: SQLiteDatabase, old: Int, new: Int) = Unit

    fun accept(id: String) {
        writableDatabase.execSQL("INSERT OR IGNORE INTO jobs VALUES (?, 'accepted')", arrayOf(id))
    }
    fun transition(id: String, from: String, to: String) {
        require(to in when (from) {
            "accepted" -> setOf("dispatching", "cancelled")
            "dispatching", "unconfirmed" -> setOf("sent", "failed", "unconfirmed")
            "sent" -> setOf("delivered")
            else -> emptySet()
        })
        writableDatabase.execSQL("UPDATE jobs SET state=? WHERE id=? AND state=?", arrayOf(to,id,from))
    }
    fun recover() {
        writableDatabase.execSQL("UPDATE jobs SET state=? WHERE state='dispatching'", arrayOf(recovery("dispatching")))
    }
    fun persist(history: JSONArray): JSONArray {
        val ids = JSONArray()
        val db = writableDatabase
        db.beginTransaction()
        try {
            repeat(history.length()) {
                val row = history.getJSONObject(it)
                reconcile(row.getString("id"),row.getString("state"))
                ids.put(row.getLong("event_id"))
            }
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return ids
    }
    fun reconcile(id: String, state: String) {
        val mapped = when (state) {
            "temporarily_failed", "permanently_failed" -> "failed"
            "dispatching", "unconfirmed", "sent", "delivered" -> state
            "accepted" -> return accept(id)
            else -> error("Unknown event state")
        }
        // Older sync responses cannot undo a terminal state or reopen an uncertain attempt.
        accept(id)
        writableDatabase.execSQL("""UPDATE jobs SET state=? WHERE id=? AND
            (state IN ('accepted','dispatching') OR
             (state='unconfirmed' AND ? IN ('failed','sent','delivered')) OR
             (state='sent' AND ?='delivered'))""", arrayOf(mapped,id,mapped,mapped))
    }
    fun counts() = readableDatabase.rawQuery("SELECT state, count(*) FROM jobs GROUP BY state",null).use {
        buildMap { while(it.moveToNext()) put(it.getString(0),it.getInt(1)) }
    }
    fun record(note: String) {
        writableDatabase.execSQL("INSERT INTO activity(note) VALUES (?)",arrayOf(note))
        writableDatabase.execSQL("DELETE FROM activity WHERE id <= (SELECT max(id)-50 FROM activity)")
    }
    fun recent() = readableDatabase.rawQuery("SELECT note FROM activity ORDER BY id DESC LIMIT 5",null).use {
        buildList { while(it.moveToNext()) add(it.getString(0)) }
    }
}
