package et.lalasms

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.ServiceInfo
import android.os.BatteryManager
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import android.os.SystemClock
import android.provider.Settings
import android.util.Log
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import org.json.JSONArray
import org.json.JSONObject

data class SimView(val sub: Int, val slot: Int, val operator: String, val mccmnc: String, val signal: Int?, val note: String, val good: Boolean, val today: Int, val minute: Int)

data class Status(
    val title: String = "Connecting…", val detail: String = "", val good: Boolean = true, val paused: Boolean = false,
    val account: String = "", val name: String = "", val sims: List<SimView> = emptyList(),
)

/** What the screen shows. */
val live = MutableStateFlow(Status())

class SendService : Service() {
    companion object {
        private const val TAG = "LalaSMS"
        @Volatile var running = false
            private set
        private val nudge = Channel<Unit>(Channel.CONFLATED)

        fun start(context: Context) {
            if (Api(context).connected) runCatching { context.startForegroundService(Intent(context, SendService::class.java)) }.onFailure { Log.w(TAG, "Could not start", it) }
        }

        /** Contact the server now instead of at the next turn. */
        fun hurry() {
            nudge.trySend(Unit)
        }
    }

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private lateinit var api: Api
    private lateinit var jobs: Jobs
    private lateinit var awake: PowerManager.WakeLock
    private val rates = ConcurrentHashMap<Int, Int>()
    private val stopped = ConcurrentHashMap.newKeySet<Int>()
    private val lanes = ConcurrentHashMap<Int, kotlinx.coroutines.Job>()
    private val limit = Limit()
    @Volatile private var startWithin = 60_000L
    @Volatile private var problem: String? = null
    @Volatile private var remotePause = false
    @Volatile private var notReady = emptySet<Int>()

    private val localPause get() = prefs().getBoolean("pause", false)

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onCreate() {
        super.onCreate()
        api = Api(this)
        jobs = Jobs(this)
        awake = getSystemService(PowerManager::class.java).newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "LalaSMS:sending")
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val note = notification("Ready")
        if (Build.VERSION.SDK_INT >= 34) startForeground(1, note, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE) else startForeground(1, note)
        if (!api.connected) {
            stopSelf()
            return START_NOT_STICKY
        }
        if (!running) {
            running = true
            @Suppress("WakelockTimeout") awake.acquire()
            scope.launch {
                jobs.recover()
                contact()
            }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        running = false
        scope.cancel()
        if (awake.isHeld) awake.release()
        super.onDestroy()
    }

    /** One conversation with the server after another: results out, new work in. */
    private suspend fun contact() {
        var misses = 0
        while (scope.isActive) {
            val wait =
                try {
                    val seconds = sync()
                    misses = 0
                    seconds * 1000L
                } catch (e: Refused) {
                    if (e.status == 401) {
                        api.forget()
                        live.value = Status("Disconnected", "This phone was disconnected in the back office.", false)
                        warn("This phone was disconnected from the back office")
                        stopSelf()
                        return
                    }
                    Log.w(TAG, "Server refused: ${e.status}")
                    misses++
                    minOf(30_000L, 3000L * misses)
                } catch (e: Exception) {
                    Log.w(TAG, "No contact: ${e.javaClass.simpleName}")
                    misses++
                    minOf(15_000L, 2000L * misses)
                }
            show(offline = misses > 1)
            withTimeoutOrNull(wait) { nudge.receive() }
        }
    }

    private fun sync(): Int {
        val sims = sims()
        val battery = registerReceiver(null as BroadcastReceiver?, IntentFilter(Intent.ACTION_BATTERY_CHANGED))
        val level = getSystemService(BatteryManager::class.java).getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY).coerceIn(0, 100)
        val charging = (battery?.getIntExtra(BatteryManager.EXTRA_PLUGGED, 0) ?: 0) != 0
        problem =
            Rules.problem(
                canSend(), Settings.Global.getInt(contentResolver, Settings.Global.AIRPLANE_MODE_ON, 0) == 1, level, charging,
                (battery?.getIntExtra(BatteryManager.EXTRA_TEMPERATURE, 0) ?: 0) / 10.0,
            )
        notReady = sims.filter { !it.ready }.map { it.sub }.toSet()
        jobs.giveUpWaiting()
        // Hand back what cannot go out in time, so another phone can take it.
        jobs.release("received<?", SystemClock.elapsedRealtime() - startWithin + 5000)
        if (localPause || remotePause || problem != null) jobs.release()
        (stopped + notReady).forEach { jobs.release("sub=?", it) }
        val done = jobs.reports("done", 200)
        val back = jobs.reports("released", 500)
        val answer =
            api.sync(
                JSONObject().put("version", BuildConfig.VERSION_NAME).put("battery", level).put("charging", charging)
                    .put("local_pause", localPause).put("default_app", isDefaultSmsApp()).put("problem", problem ?: JSONObject.NULL)
                    .put("sims", JSONArray(sims.map {
                        JSONObject().put("sub", it.sub).put("slot", it.slot).put("operator", it.operator.take(80)).put("mccmnc", it.mccmnc)
                            .put("phone", it.phone ?: JSONObject.NULL).put("ready", it.ready).put("signal", it.signal ?: JSONObject.NULL)
                    }))
                    .put("results", JSONArray(done.map {
                        JSONObject().put("id", it.id).put("lease", it.lease).put("state", it.result).put("code", it.code ?: JSONObject.NULL).put("modem", it.modem ?: JSONObject.NULL)
                    }))
                    .put("released", JSONArray(back.map { JSONObject().put("id", it.id).put("lease", it.lease) }))
            )
        val now = SystemClock.elapsedRealtime()
        jobs.reported(done)
        jobs.reported(back)
        remotePause = answer.getBoolean("paused")
        startWithin = answer.getLong("start_within") * 1000
        val list = answer.getJSONArray("sims")
        for (i in 0 until list.length()) {
            val s = list.getJSONObject(i)
            rates[s.getInt("sub")] = s.getInt("rate")
            if (s.getBoolean("stop")) stopped.add(s.getInt("sub")) else stopped.remove(s.getInt("sub"))
        }
        val bodies = answer.optJSONObject("bodies") ?: JSONObject()
        val work = answer.getJSONArray("jobs")
        for (i in 0 until work.length()) {
            val j = work.getJSONObject(i)
            jobs.add(Job(j.getLong("id"), j.getString("lease"), j.getInt("sub"), j.getString("to"), bodies.getString(j.getString("send")), now))
        }
        val latest = answer.optInt("latest")
        if (latest > BuildConfig.VERSION_CODE && prefs().getInt("latest", 0) != latest) warn("A new version of LalaSMS is ready. Open the app to update.")
        prefs().edit().putInt("latest", latest).putString("account", answer.getString("account")).putString("name", answer.getString("name")).apply()
        sims.forEach { sim -> if (lanes[sim.sub]?.isActive != true) lanes[sim.sub] = scope.launch { lane(sim.sub) } }
        // Results waiting beyond one page, or work just handed back: go again right away.
        return if (done.size == 200) 0 else answer.getInt("wait")
    }

    /** Sends the texts of one SIM, evenly spaced. */
    private suspend fun lane(sub: Int) {
        val pace = Pace()
        while (scope.isActive) {
            val job = if (localPause || remotePause || problem != null || sub in stopped || sub in notReady) null else jobs.next(sub)
            if (job == null || jobs.inFlight(sub) >= Rules.IN_FLIGHT) {
                delay(250)
                continue
            }
            val parts =
                try {
                    smsManager(sub).divideMessage(job.body)
                } catch (e: Exception) {
                    Log.w(TAG, "SIM not usable", e)
                    delay(2000)
                    continue
                }
            val pause = pace.wait(SystemClock.elapsedRealtime())
            if (pause > 0) {
                delay(minOf(pause, 500))
                continue
            }
            val now = SystemClock.elapsedRealtime()
            if (now - job.received > startWithin - 5000) {
                jobs.release("id=?", job.id)
                hurry()
                continue
            }
            if (!isDefaultSmsApp() && !limit.take(now, parts.size)) {
                delay(500)
                continue
            }
            if (!jobs.start(job, parts.size)) continue
            pace.used(now, parts.size, rates[sub] ?: 20)
            try {
                sendJob(job, parts)
            } catch (e: Exception) {
                Log.w(TAG, "Send refused", e)
                jobs.refused(job, if (e is SecurityException) 33 else 1)
            }
        }
    }

    private fun show(offline: Boolean) {
        val now = System.currentTimeMillis()
        val midnight = java.time.LocalDate.now().atStartOfDay(java.time.ZoneId.systemDefault()).toInstant().toEpochMilli()
        val views =
            sims().map { s ->
                val minute = jobs.sentSince(now - 60_000, s.sub)
                val note =
                    when {
                        !s.ready -> "No mobile signal"
                        s.sub in stopped -> "Resting. See the back office."
                        minute > 0 -> "Sending $minute a minute"
                        else -> "Ready"
                    }
                SimView(s.sub, s.slot + 1, s.operator, s.mccmnc, s.signal, note, s.ready && s.sub !in stopped, jobs.sentSince(midnight, s.sub), minute)
            }
        val speed = views.sumOf { it.minute }
        val paused = localPause || remotePause
        val (title, detail) =
            when {
                localPause -> "Paused" to "This phone sends nothing until you continue."
                remotePause -> "Paused" to "Paused in the back office."
                problem != null -> "Stopped" to problem!!
                offline -> "No connection" to "Check the internet. Sending continues by itself."
                views.isEmpty() -> "No SIM card" to "Put a SIM card in this phone."
                jobs.waiting() > 0 || speed > 0 -> "Sending" to if (speed > 0) "$speed SMS a minute" else "Starting…"
                else -> "Ready" to "Waiting for messages from the back office."
            }
        val good = !paused && problem == null && !offline && views.any { it.good }
        val before = live.value
        live.value = Status(title, detail, good, paused, prefs().getString("account", "")!!, prefs().getString("name", "")!!, views)
        if (before.title != title || before.detail != detail) getSystemService(NotificationManager::class.java).notify(1, notification("$title. $detail"))
    }

    private fun notification(text: String): Notification {
        getSystemService(NotificationManager::class.java).createNotificationChannel(NotificationChannel("sending", "Sending", NotificationManager.IMPORTANCE_LOW))
        return Notification.Builder(this, "sending").setSmallIcon(R.drawable.delivered_notification).setContentTitle("LalaSMS").setContentText(text)
            .setOngoing(true).setContentIntent(openApp()).build()
    }
}

fun Context.openApp(thread: String? = null): PendingIntent =
    PendingIntent.getActivity(
        this, thread.hashCode(), Intent(this, MainActivity::class.java).putExtra("chat", thread).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
    )

fun Context.warn(text: String) = notifyMessage("LalaSMS", text, null)

class StartReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        SendService.start(context)
    }
}

/** Brings the sender back if the phone maker's battery saver closed it. */
class Watch(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    companion object {
        fun schedule(context: Context) {
            WorkManager.getInstance(context).enqueueUniquePeriodicWork("watch", ExistingPeriodicWorkPolicy.KEEP, PeriodicWorkRequestBuilder<Watch>(15, TimeUnit.MINUTES).build())
        }
    }

    override suspend fun doWork(): Result {
        if (!SendService.running) SendService.start(applicationContext)
        return Result.success()
    }
}
