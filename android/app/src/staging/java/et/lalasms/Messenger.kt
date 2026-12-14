package et.lalasms

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.NotificationManager
import android.app.role.RoleManager
import android.content.*
import android.database.ContentObserver
import android.graphics.Color
import android.net.Uri
import android.os.*
import android.os.SystemClock
import android.provider.ContactsContract.CommonDataKinds.Phone
import android.provider.Settings
import android.provider.Telephony
import android.telephony.PhoneNumberUtils
import android.view.View
import android.webkit.*
import android.widget.FrameLayout
import androidx.activity.ComponentActivity
import androidx.activity.OnBackPressedCallback
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.lifecycle.lifecycleScope
import androidx.work.*
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.*
import org.json.JSONArray
import org.json.JSONObject

private const val ORIGIN = "https://appassets.androidplatform.net"
private const val ROOT = "$ORIGIN/ui/"
private const val HOME = ROOT + "index.html"

class Messenger : ComponentActivity() {
    private lateinit var web: WebView
    private var port: WebMessagePort? = null
    private val sync by lazy { Sync(applicationContext) }
    private val prefs by lazy { smsPrefs() }
    private var refreshJob: Job? = null
    private var initial = true
    private var busy = false
    private var limit = 500
    private var thread = -1
    private var review = emptyList<JSONObject>()
    private var exportBody: String? = null
    @Volatile private var foreground = false
    @Volatile private var running = false
    @Volatile private var generation = 0

    private val observer =
        object : ContentObserver(Handler(Looper.getMainLooper())) {
            override fun onChange(selfChange: Boolean) {
                refresh()
            }
        }
    private val permissions =
        registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
            refresh()
        }
    private val role =
        registerForActivityResult(ActivityResultContracts.StartActivityForResult()) {
            event("role", holdsRole())
            refresh()
        }
    private val picker =
        registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { r ->
            if (r.resultCode == Activity.RESULT_OK && ready())
                runCatching {
                        val uri = r.data?.data ?: return@runCatching
                        check(uri.scheme == "content" && uri.authority == "com.android.contacts")
                        contentResolver
                            .query(uri, arrayOf(Phone.NUMBER, Phone.DISPLAY_NAME), null, null, null)
                            ?.use {
                                check(it.moveToFirst())
                                val phone =
                                    PhoneNumberUtils.stripSeparators(it.getString(0).orEmpty())
                                val name = it.getString(1).orEmpty()
                                prefs.edit().putString("name:$phone", name).apply()
                                event("contact", JSONObject().put("phone", phone).put("name", name))
                            }
                    }
                    .onFailure { notice("Could not read this contact. Enter the number manually.") }
        }
    private val export =
        registerForActivityResult(ActivityResultContracts.CreateDocument("text/csv")) { uri ->
            val text = exportBody
            exportBody = null
            if (uri != null && text != null && ready())
                work {
                    withContext(Dispatchers.IO) {
                        checkNotNull(contentResolver.openOutputStream(uri)).bufferedWriter().use {
                            it.write(text)
                        }
                    }
                    notice("Report saved")
                }
        }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        scheduleUploads()
        if (sync.prefs.contains("key")) scheduleMonitor()
        web = WebView(this)
        web.importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS
        web.settings.apply {
            javaScriptEnabled = true
            allowFileAccess = false
            allowContentAccess = false
            blockNetworkLoads = true
            cacheMode = WebSettings.LOAD_NO_CACHE
            setSupportMultipleWindows(false)
        }
        web.webViewClient =
            object : WebViewClient() {
                override fun shouldOverrideUrlLoading(v: WebView, r: WebResourceRequest) = true

                // Only packaged assets can be loaded, including subresources.
                override fun shouldInterceptRequest(
                    v: WebView,
                    r: WebResourceRequest,
                ): WebResourceResponse {
                    val name = r.url.toString().removePrefix(ROOT)
                    val mime =
                        when (name) {
                            "index.html" -> "text/html"
                            "layout.css" -> "text/css"
                            "art.js",
                            "icons.js",
                            "app.js",
                            "messages.js",
                            "business.js",
                            "settings.js" -> "application/javascript"
                            "delivered.svg" -> "image/svg+xml"
                            "font.ttf",
                            "eth.ttf" -> "font/ttf"
                            else -> null
                        }
                    if (mime == null || r.url.toString() != ROOT + name || r.method != "GET")
                        return WebResourceResponse(
                            "text/plain",
                            "UTF-8",
                            403,
                            "Forbidden",
                            emptyMap(),
                            null,
                        )
                    return WebResourceResponse(
                        mime,
                        if (mime.startsWith("font/")) null else "UTF-8",
                        assets.open("ui/$name"),
                    )
                }

                override fun onPageFinished(v: WebView, url: String) {
                    if (url != HOME || v.url != HOME || port != null) return
                    val channel = v.createWebMessageChannel()
                    port = channel[0]
                    channel[0].setWebMessageCallback(
                        object : WebMessagePort.WebMessageCallback() {
                            override fun onMessage(p: WebMessagePort, m: WebMessage) {
                                if (foreground && web.url == HOME)
                                    runCatching { handle(JSONObject(m.data ?: return)) }
                                        .onFailure {
                                            notice("Action unavailable. Check device settings.")
                                        }
                            }
                        }
                    )
                    v.postWebMessage(WebMessage("init", arrayOf(channel[1])), Uri.parse(ORIGIN))
                }
            }
        val frame = FrameLayout(this).apply { addView(web) }
        setContentView(frame)
        ViewCompat.setOnApplyWindowInsetsListener(frame) { v, insets ->
            val i =
                insets.getInsets(
                    WindowInsetsCompat.Type.systemBars() or
                        WindowInsetsCompat.Type.ime() or
                        WindowInsetsCompat.Type.displayCutout()
                )
            v.setPadding(i.left, i.top, i.right, i.bottom)
            WindowInsetsCompat.CONSUMED
        }
        onBackPressedDispatcher.addCallback(
            this,
            object : OnBackPressedCallback(true) {
                override fun handleOnBackPressed() {
                    if (port == null) finish() else event("back")
                }
            },
        )
        web.loadUrl(HOME)
    }

    override fun onResume() {
        super.onResume()
        foreground = true
        if (!holdsRole()) pause()
        if (ready())
            contentResolver.registerContentObserver(Telephony.Sms.CONTENT_URI, true, observer)
        refresh()
    }

    override fun onPause() {
        foreground = false
        generation++
        if (running) pause()
        refreshJob?.cancel()
        contentResolver.unregisterContentObserver(observer)
        super.onPause()
    }

    override fun onDestroy() {
        port?.close()
        port = null
        web.destroy()
        super.onDestroy()
    }

    private fun scheduleMonitor() {
        WorkManager.getInstance(applicationContext)
            .enqueueUniquePeriodicWork(
                "heartbeat",
                ExistingPeriodicWorkPolicy.KEEP,
                PeriodicWorkRequestBuilder<Monitor>(15, TimeUnit.MINUTES)
                    .setConstraints(
                        Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
                    )
                    .build(),
            )
    }

    private fun event(kind: String, value: Any = true) {
        port?.postMessage(WebMessage(JSONObject().put("kind", kind).put("value", value).toString()))
    }

    private fun notice(text: String) = event("notice", text)

    private fun refresh() {
        if (port == null || !foreground) return
        refreshJob?.cancel()
        refreshJob =
            lifecycleScope.launch {
                delay(60)
                try {
                    val data = withContext(Dispatchers.IO) { phoneState(limit, thread) }
                    if (!foreground || (data.getBoolean("ready") && !ready())) return@launch
                    if (initial) {
                        val route = intent.initialRoute()
                        if (route.optInt("thread", -1) > 0 && thread < 0) {
                            thread = route.getInt("thread")
                            refresh()
                            return@launch
                        }
                        data.put("route", route)
                        initial = false
                    }
                    event("state", data)
                } catch (e: CancellationException) {
                    throw e
                } catch (_: Exception) {
                    event("unavailable")
                }
            }
    }

    private fun work(action: suspend () -> Unit) {
        if (busy) {
            notice("Please wait for the current action to finish.")
            return
        }
        busy = true
        event("busy")
        lifecycleScope.launch {
            try {
                action()
            } catch (e: CancellationException) {
                throw e
            } catch (_: Exception) {
                event(
                    "error",
                    "Could not confirm this action. Check access, connection and message history before retrying.",
                )
            } finally {
                busy = false
                event("busy", false)
                refresh()
            }
        }
    }

    private fun handle(m: JSONObject) {
        when (val cmd = m.getString("cmd")) {
            "init",
            "refresh" -> refresh()
            "close" -> finish()
            "bars" -> {
                val dark = m.getBoolean("dark")
                val surface = Color.parseColor(if (dark) "#0C1622" else "#F5F8FB")
                web.setBackgroundColor(surface)
                (web.parent as? View)?.setBackgroundColor(surface)
                WindowCompat.getInsetsController(window, web).apply {
                    isAppearanceLightStatusBars = !dark
                    isAppearanceLightNavigationBars = !dark
                }
            }
            "role" ->
                role.launch(
                    getSystemService(RoleManager::class.java)
                        .createRequestRoleIntent(RoleManager.ROLE_SMS)
                )
            "permissions" ->
                permissions.launch(
                    buildList {
                            add(Manifest.permission.READ_PHONE_STATE)
                            if (holdsRole())
                                addAll(
                                    listOf(
                                        Manifest.permission.SEND_SMS,
                                        Manifest.permission.READ_SMS,
                                        Manifest.permission.RECEIVE_SMS,
                                    )
                                )
                            if (Build.VERSION.SDK_INT >= 33)
                                add(Manifest.permission.POST_NOTIFICATIONS)
                        }
                        .toTypedArray()
                )
            "settings" ->
                startActivity(
                    when (m.optString("page")) {
                        "default" -> Intent(Settings.ACTION_MANAGE_DEFAULT_APPS_SETTINGS)
                        "notifications" ->
                            Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                                .putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
                        "size" -> Intent(Settings.ACTION_DISPLAY_SETTINGS)
                        "language" -> Intent(Settings.ACTION_LOCALE_SETTINGS)
                        else ->
                            Intent(
                                Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                                Uri.parse("package:$packageName"),
                            )
                    }
                )
            "pref" -> {
                val key = m.getString("key")
                val editor = prefs.edit()
                when (key) {
                    "started",
                    "dark",
                    "receipts",
                    "preview" -> editor.putBoolean(key, m.getBoolean("value"))
                    "pace" -> editor.putInt(key, m.getInt("value").coerceIn(10, 120))
                    "sub" -> editor.putInt(key, m.getInt("value"))
                    else -> {
                        check(
                            ready() &&
                                key.substringBefore(':') in
                                    listOf("star", "mute", "archive", "block") &&
                                ':' in key
                        )
                        editor.putBoolean(key, m.getBoolean("value"))
                    }
                }
                editor.apply()
                refresh()
            }
            "pause" -> {
                pause()
                refresh()
            }
            "resume" -> {
                check(ready() && !busy && !pendingStop() && !prefs.getBoolean("stopReview", false))
                sync.prefs.edit().putBoolean("pause", false).apply()
                refresh()
            }
            "pair",
            "sync",
            "queue" ->
                work {
                    val queue =
                        withContext(Dispatchers.IO) {
                            if (cmd == "pair") {
                                check(!sync.prefs.contains("key"))
                                sync.enroll(
                                    m.getString("host").trim().trimEnd('/'),
                                    m.getString("code").trim(),
                                )
                                scheduleMonitor()
                            }
                            sync.heartbeat()
                            syncStops(sync)
                            Parts(applicationContext).use { it.upload(sync) }
                            if (cmd == "queue") sync.authorized("pilot/queue", JSONObject())
                            else null
                        }
                    event("connected", cmd)
                    if (queue != null) event("queue", queue)
                }
            else -> {
                check(ready())
                smsAction(cmd, m)
            }
        }
    }

    private fun smsAction(cmd: String, m: JSONObject) {
        when (cmd) {
            "verified" -> {
                prefs.edit().remove("stopReview").apply()
                refresh()
            }
            "more" -> {
                limit += 500
                refresh()
            }
            "pick" -> picker.launch(Intent(Intent.ACTION_PICK, Phone.CONTENT_URI))
            "copy" ->
                getSystemService(ClipboardManager::class.java)
                    .setPrimaryClip(ClipData.newPlainText("SMS", m.getString("body")))
            "draft" ->
                prefs
                    .edit()
                    .putString("to", m.getString("to").take(60))
                    .putString("draft", m.getString("body").take(1600))
                    .apply()
            "templates" -> {
                val items = m.getJSONArray("items")
                require(
                    items.length() <= 100 &&
                        (0 until items.length()).all { items.getString(it).length <= 1600 }
                )
                prefs.edit().remove("template").putString("templates", items.toString()).apply()
                refresh()
            }
            "preview" -> {
                val body = m.getString("body")
                val sub = m.getInt("sub")
                require(body.length in 1..1600 && body.isNotBlank())
                val parts = manager(sub).divideMessage(body)
                event("preview", m.put("count", parts.size).put("encoding", encoding(body)))
            }
            "export" -> {
                exportBody = m.getString("csv")
                export.launch("LalaSMS-report.csv")
            }
            "openThread",
            "read",
            "delete",
            "share" -> {
                val id = m.getLong("id")
                val target = ContentUris.withAppendedId(Telephony.Sms.CONTENT_URI, id)
                if (cmd == "openThread") thread = m.getInt("thread")
                lifecycleScope.launch {
                    runCatching {
                            withContext(Dispatchers.IO) {
                                check(ready())
                                when (cmd) {
                                    "delete" -> {
                                        check(contentResolver.delete(target, null, null) == 1)
                                        prefs.edit().remove("star:$id").apply()
                                    }
                                    "share" ->
                                        contentResolver
                                            .query(
                                                target,
                                                arrayOf(
                                                    "address",
                                                    "sub_id",
                                                    "date",
                                                    "body",
                                                    "type",
                                                ),
                                                null,
                                                null,
                                                null,
                                            )
                                            ?.use {
                                                check(
                                                    it.moveToFirst() &&
                                                        it.getInt(4) == 1 &&
                                                        it.getString(3) == m.getString("body")
                                                )
                                                shareReply(
                                                    id,
                                                    it.getString(0),
                                                    it.getInt(1),
                                                    it.getLong(2),
                                                    it.getString(3),
                                                )
                                            } ?: error("Missing reply")
                                    "read" ->
                                        contentResolver.update(
                                            target,
                                            ContentValues().apply {
                                                put("read", if (m.getBoolean("value")) 1 else 0)
                                            },
                                            null,
                                            null,
                                        )
                                    else -> {
                                        val t = m.getInt("thread")
                                        contentResolver.update(
                                            Telephony.Sms.CONTENT_URI,
                                            ContentValues().apply {
                                                put("read", 1)
                                                put("seen", 1)
                                            },
                                            "thread_id=? AND type=1 AND read=0",
                                            arrayOf(t.toString()),
                                        )
                                        getSystemService(NotificationManager::class.java).cancel(t)
                                    }
                                }
                            }
                            if (cmd == "share") notice("Reply shared")
                            refresh()
                        }
                        .onFailure {
                            notice(
                                if (cmd == "share")
                                    "Reply wasn’t confirmed. Check for private information or an unmatched sender."
                                else "Check access to message history."
                            )
                        }
                }
            }
            "send" -> {
                val epoch = generation
                val phone = m.getString("to")
                val body = m.getString("body")
                val sub = m.getInt("sub")
                work {
                    withContext(Dispatchers.IO) {
                        submitSms(phone, body, sub) { foreground && generation == epoch }
                    }
                    if (!m.optBoolean("external")) prefs.edit().remove("to").remove("draft").apply()
                    event("sent", phone)
                }
            }
            "review" -> {
                val ids = m.getJSONArray("ids")
                require(ids.length() in 1..10)
                val unique = List(ids.length()) { ids.getLong(it) }.distinct()
                work {
                    review = emptyList()
                    review =
                        withContext(Dispatchers.IO) {
                            sync.heartbeat()
                            unique.map {
                                sync.authorized("pilot/review", JSONObject().put("id", it))
                            }
                        }
                    event("review", JSONArray(review))
                }
            }
            "batch" -> {
                check(!busy && review.isNotEmpty() && !sync.prefs.getBoolean("pause", true))
                val jobs = review
                review = emptyList()
                work { sendReviewed(jobs) }
            }
        }
    }

    private fun pause() {
        running = false
        sync.prefs.edit().putBoolean("pause", true).apply()
    }

    private suspend fun sendReviewed(jobs: List<JSONObject>) {
        val spacing = prefs.getInt("pace", 30).coerceIn(10, 120) * 1000L
        running = true
        fun active() = foreground && running && !sync.prefs.getBoolean("pause", true)
        try {
            jobs.forEachIndexed { index, item ->
                check(active())
                val attempt =
                    withContext(Dispatchers.IO) {
                        sync.heartbeat()
                        submitSms(
                            item.getString("phone"),
                            item.getString("body"),
                            item.getInt("subscription"),
                            item,
                            ::active,
                        )
                    }
                val started = SystemClock.elapsedRealtime()
                event("submitted", item.getLong("id"))
                while (true) {
                    check(active() && SystemClock.elapsedRealtime() - started < 90000)
                    val result =
                        withContext(Dispatchers.IO) {
                            Parts(applicationContext).use { it.submitted(attempt) }
                        }
                    if (result != null) {
                        check(result)
                        break
                    }
                    delay(1000)
                }
                event("progress", index + 1)
                if (index < jobs.lastIndex)
                    while (SystemClock.elapsedRealtime() - started < spacing) {
                        check(active())
                        delay(500)
                    }
            }
            event("complete")
        } catch (e: Exception) {
            pause()
            event("stopped")
            if (e is CancellationException) throw e
        } finally {
            running = false
        }
    }
}
