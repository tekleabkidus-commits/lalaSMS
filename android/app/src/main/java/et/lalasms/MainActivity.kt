package et.lalasms

import android.annotation.SuppressLint
import android.app.role.RoleManager
import android.content.Context
import android.content.Intent
import android.database.ContentObserver
import android.net.Uri
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import android.provider.Telephony
import android.text.format.DateUtils
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.CutCornerShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

private val Navy = Color(0xFF16283E)
private val Lime = Color(0xFFC9FA66)

class MainActivity : ComponentActivity() {
    private var chat by mutableStateOf<String?>(null)
    private var draft by mutableStateOf("")

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        if (savedInstanceState == null) open(intent)
        SendService.start(this)
        Watch.schedule(this)
        setContent {
            val dark = isSystemInDarkTheme()
            MaterialTheme(
                if (dark)
                    darkColorScheme(
                        primary = Lime, onPrimary = Navy, background = Color(0xFF0E1A29), surface = Color(0xFF0E1A29), onSurface = Color(0xFFEAF2FB), onBackground = Color(0xFFEAF2FB),
                        surfaceContainer = Color(0xFF16263A), surfaceVariant = Color(0xFF233B57), onSurfaceVariant = Color(0xFFA3B6CA), secondaryContainer = Lime, onSecondaryContainer = Navy,
                    )
                else
                    lightColorScheme(
                        primary = Navy, onPrimary = Color.White, background = Color(0xFFEEF3F9), surface = Color(0xFFEEF3F9), onSurface = Navy, onBackground = Navy,
                        surfaceContainer = Color.White, surfaceVariant = Color(0xFFDCEAF8), onSurfaceVariant = Color(0xFF53657A), secondaryContainer = Lime, onSecondaryContainer = Navy,
                    )
            ) {
                Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) { App(chat, draft) { chat = it; draft = "" } }
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        open(intent)
    }

    private fun open(intent: Intent) {
        val to = intent.data?.schemeSpecificPart?.substringBefore('?')?.let(Uri::decode)
        if (intent.action == Intent.ACTION_SENDTO && to != null) {
            chat = to
            draft = intent.getStringExtra("sms_body").orEmpty()
        } else intent.getStringExtra("chat")?.let { chat = it }
    }
}

private fun Context.say(text: String) = Toast.makeText(this, text, Toast.LENGTH_LONG).show()

@Composable
private fun App(chat: String?, draft: String, open: (String?) -> Unit) {
    val context = LocalContext.current
    val api = remember { Api(context) }
    var connected by remember { mutableStateOf(api.connected) }
    val status by live.collectAsState()
    LaunchedEffect(status) { connected = api.connected }
    var inbox by rememberSaveable { mutableStateOf(false) }
    if (chat != null) {
        BackHandler { open(null) }
        return Thread(chat, draft) { open(null) }
    }
    if (!connected) return Connect(api) { connected = true }
    Scaffold(
        bottomBar = {
            NavigationBar(containerColor = MaterialTheme.colorScheme.surfaceContainer) {
                NavigationBarItem(!inbox, { inbox = false }, { Icon(painterResource(R.drawable.ic_send), null) }, label = { Text("Sending") })
                NavigationBarItem(inbox, { inbox = true }, { Icon(painterResource(R.drawable.ic_inbox), null) }, label = { Text("Inbox") })
            }
        }
    ) { space ->
        Box(Modifier.padding(space)) { if (inbox) Inbox(open) else Sending(status, api) { connected = false } }
    }
}

@Composable
private fun Connect(api: Api, done: () -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var username by rememberSaveable { mutableStateOf("") }
    var password by rememberSaveable { mutableStateOf("") }
    var server by rememberSaveable { mutableStateOf(api.server.removePrefix("https://")) }
    var other by rememberSaveable { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf("") }
    fun go() {
        if (busy || username.isBlank() || password.isBlank()) return
        scope.launch {
            busy = true
            error = ""
            try {
                withContext(Dispatchers.IO) { api.connect(server, username, password) }
                live.value = Status(account = context.prefs().getString("account", "")!!)
                SendService.start(context)
                done()
            } catch (e: Refused) {
                error = e.message!!
            } catch (_: Exception) {
                error = "Could not reach the server. Check the internet and try again."
            }
            busy = false
        }
    }
    Column(Modifier.safeDrawingPadding().verticalScroll(rememberScrollState()).padding(24.dp), verticalArrangement = Arrangement.spacedBy(16.dp)) {
        Spacer(Modifier.height(24.dp))
        Box(Modifier.size(72.dp).clip(RoundedCornerShape(24.dp)).background(Navy), Alignment.Center) { Image(painterResource(R.drawable.lala), null, Modifier.size(104.dp)) }
        Text("Connect this phone", style = MaterialTheme.typography.headlineMedium, fontWeight = FontWeight.Bold)
        Text("In the back office, open Phones and tap Connect a phone. Type the username and password you see there.", color = MaterialTheme.colorScheme.onSurfaceVariant)
        val plain = KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, keyboardType = KeyboardType.Password, imeAction = ImeAction.Next)
        OutlinedTextField(username, { username = it }, Modifier.fillMaxWidth(), label = { Text("Username") }, singleLine = true, keyboardOptions = plain)
        OutlinedTextField(
            password, { password = it }, Modifier.fillMaxWidth(), label = { Text("Password") }, singleLine = true,
            keyboardOptions = plain.copy(imeAction = ImeAction.Done), keyboardActions = KeyboardActions(onDone = { go() }),
        )
        if (other) OutlinedTextField(server, { server = it }, Modifier.fillMaxWidth(), label = { Text("Server address") }, singleLine = true, keyboardOptions = plain)
        if (error.isNotEmpty()) Text(error, color = MaterialTheme.colorScheme.error, fontWeight = FontWeight.SemiBold)
        Button({ go() }, Modifier.fillMaxWidth().height(56.dp), enabled = !busy && username.isNotBlank() && password.isNotBlank(), shape = RoundedCornerShape(12.dp)) {
            Text(if (busy) "Connecting…" else "Connect", style = MaterialTheme.typography.titleMedium)
        }
        if (!other) TextButton({ other = true }) { Text("Use another server") }
    }
}

@SuppressLint("BatteryLife")
@Composable
private fun Setup() {
    val context = LocalContext.current
    var look by remember { mutableIntStateOf(0) }
    var refused by rememberSaveable { mutableStateOf(false) }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { look++ }
    LaunchedEffect(Unit) { while (true) { delay(3000); look++ } }
    val permissions = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { answer ->
        look++
        if (answer[android.Manifest.permission.SEND_SMS] == false) refused = true
        SendService.hurry()
    }
    val role = rememberLauncherForActivityResult(ActivityResultContracts.StartActivityForResult()) {
        look++
        if (!context.isDefaultSmsApp()) refused = true
        SendService.hurry()
    }
    val battery = rememberLauncherForActivityResult(ActivityResultContracts.StartActivityForResult()) { look++ }
    val steps = remember(look) {
        buildList {
            if (!context.isDefaultSmsApp())
                add(Triple("Make LalaSMS the default SMS app", "Without this, Android stops the phone at about 30 SMS a minute.") {
                    role.launch(context.getSystemService(RoleManager::class.java).createRequestRoleIntent(RoleManager.ROLE_SMS))
                })
            if (needed.any { !context.allowed(it) }) add(Triple("Allow SMS, phone and notifications", "Needed to send with your SIM cards.") { permissions.launch(needed.toTypedArray()) })
            if (!context.getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(context.packageName))
                add(Triple("Let it work when the screen is off", "Choose Allow, so sending does not stop at night.") {
                    battery.launch(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:${context.packageName}")))
                })
        }
    }
    if (steps.isEmpty()) return
    Column(Modifier.fillMaxWidth().clip(RoundedCornerShape(18.dp)).background(MaterialTheme.colorScheme.surfaceContainer).padding(18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        val (title, why, act) = steps.first()
        Text(if (steps.size == 1) "One step left" else "${steps.size} steps left", color = MaterialTheme.colorScheme.onSurfaceVariant)
        Text(title, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text(why)
        Button(act, Modifier.fillMaxWidth().height(52.dp), shape = RoundedCornerShape(12.dp)) { Text("Continue") }
        if (refused) {
            Text("If Android blocks this, open App info, tap the three dots at the top, choose Allow restricted settings, then come back.", color = MaterialTheme.colorScheme.onSurfaceVariant)
            OutlinedButton({ context.startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:${context.packageName}"))) }) { Text("Open App info") }
        }
    }
}

/** Appears once the server has a newer app than this one. Android puts it over the old one and keeps everything. */
@Composable
private fun Update(status: Status, api: Api) {
    val context = LocalContext.current
    val newer = remember(status) { context.prefs().getInt("latest", 0) > BuildConfig.VERSION_CODE }
    if (!newer) return
    Column(Modifier.fillMaxWidth().clip(RoundedCornerShape(18.dp)).background(MaterialTheme.colorScheme.surfaceContainer).padding(18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        Text("A new version is ready", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text("Download it, open the file and tap Update. This phone stays connected.")
        Button(
            { runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse("${api.server}/app"))) }.onFailure { context.say("Open ${api.server}/app in a browser.") } },
            Modifier.fillMaxWidth().height(52.dp), shape = RoundedCornerShape(12.dp),
        ) { Text("Download update") }
    }
}

@Composable
private fun Sending(status: Status, api: Api, left: () -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var leave by remember { mutableStateOf(false) }
    val local = context.prefs().getBoolean("pause", false)
    Column(Modifier.verticalScroll(rememberScrollState()).padding(18.dp), verticalArrangement = Arrangement.spacedBy(16.dp)) {
        Text(status.account.ifEmpty { "LalaSMS" }, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Column(Modifier.fillMaxWidth().clip(RoundedCornerShape(22.dp)).background(Navy).padding(22.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Box(Modifier.size(12.dp).clip(CircleShape).background(if (status.good) Lime else Color(0xFFFFC766)))
                Spacer(Modifier.width(12.dp))
                Text(status.title, style = MaterialTheme.typography.headlineLarge, fontWeight = FontWeight.Bold, color = Color.White)
            }
            Text(status.detail, color = Color(0xFFCFE0F2))
            Spacer(Modifier.height(8.dp))
            Button(
                {
                    context.prefs().edit().putBoolean("pause", !local).commit()
                    live.value = status.copy(title = if (local) "Ready" else "Paused", detail = "", good = local, paused = !local)
                    SendService.hurry()
                },
                Modifier.fillMaxWidth().height(52.dp), shape = RoundedCornerShape(12.dp),
                colors = ButtonDefaults.buttonColors(if (local) Lime else Color(0xFF2B4462), if (local) Navy else Color.White),
            ) { Text(if (local) "Continue sending" else "Pause this phone") }
        }
        Setup()
        Update(status, api)
        status.sims.forEach { sim ->
            val network = when { sim.mccmnc.startsWith("63601") -> Color(0xFF2F8F4E); sim.mccmnc.startsWith("63602") -> Color(0xFFC8372D); else -> Color(0xFF53657A) }
            Row(Modifier.fillMaxWidth().height(IntrinsicSize.Min).clip(CutCornerShape(topEnd = 24.dp)).background(MaterialTheme.colorScheme.surfaceContainer)) {
                Box(Modifier.width(7.dp).fillMaxHeight().background(network))
                Column(Modifier.weight(1f).padding(16.dp)) {
                    Text(sim.operator, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
                    Text("SIM ${sim.slot}. ${sim.note}", color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                Column(Modifier.padding(16.dp).padding(end = 14.dp), horizontalAlignment = Alignment.End) {
                    Text("${sim.today}", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
                    Text("today", color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
        TextButton({ leave = true }) { Text("Disconnect this phone", color = MaterialTheme.colorScheme.onSurfaceVariant) }
    }
    if (leave)
        AlertDialog(
            { leave = false },
            title = { Text("Disconnect this phone?") },
            text = { Text("It stops sending for ${status.account}. You can connect it again with the username and password.") },
            confirmButton = {
                TextButton({
                    scope.launch {
                        try {
                            withContext(Dispatchers.IO) { api.disconnect() }
                            context.stopService(Intent(context, SendService::class.java))
                            left()
                        } catch (_: Exception) {
                            context.say("Could not reach the server. Try again.")
                        }
                        leave = false
                    }
                }) { Text("Disconnect") }
            },
            dismissButton = { TextButton({ leave = false }) { Text("Cancel") } },
        )
}

/** Reads again whenever the phone's messages change. */
@Composable
private fun <T> watched(start: T, read: Context.() -> T): State<T> {
    val context = LocalContext.current
    var change by remember { mutableIntStateOf(0) }
    DisposableEffect(Unit) {
        val observer = object : ContentObserver(null) { override fun onChange(self: Boolean) { change++ } }
        runCatching { context.contentResolver.registerContentObserver(Telephony.Sms.CONTENT_URI, true, observer) }
        onDispose { context.contentResolver.unregisterContentObserver(observer) }
    }
    return produceState(start, change) {
        if (change > 0) delay(200)
        value = withContext(Dispatchers.IO) { runCatching { context.read() }.getOrDefault(start) }
    }
}

private fun ago(time: Long) = DateUtils.getRelativeTimeSpanString(time, System.currentTimeMillis(), DateUtils.MINUTE_IN_MILLIS, DateUtils.FORMAT_ABBREV_RELATIVE).toString()

@Composable
private fun Inbox(open: (String?) -> Unit) {
    val chats by watched<List<Chat>?>(null) { chats() }
    var writing by remember { mutableStateOf(false) }
    Scaffold(
        floatingActionButton = { ExtendedFloatingActionButton({ writing = true }, containerColor = Lime, contentColor = Navy) { Icon(painterResource(R.drawable.ic_new), null); Spacer(Modifier.width(8.dp)); Text("New message") } },
        contentWindowInsets = WindowInsets(0),
    ) { space ->
        LazyColumn(Modifier.padding(space).fillMaxSize(), contentPadding = PaddingValues(18.dp, 18.dp, 18.dp, 96.dp)) {
            item { Text("Inbox", Modifier.padding(bottom = 12.dp), style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold) }
            if (chats?.isEmpty() == true) item { Text("Messages people send to this phone appear here.", color = MaterialTheme.colorScheme.onSurfaceVariant) }
            items(chats.orEmpty(), { it.address }) { c ->
                Row(Modifier.fillMaxWidth().clickable { open(c.address) }.padding(vertical = 14.dp), verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text(c.address, fontWeight = if (c.unread > 0) FontWeight.Bold else FontWeight.SemiBold)
                        Text(c.last, maxLines = 1, overflow = TextOverflow.Ellipsis, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    Spacer(Modifier.width(12.dp))
                    Column(horizontalAlignment = Alignment.End) {
                        Text(ago(c.date), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                        if (c.unread > 0) Badge(containerColor = Lime, contentColor = Navy) { Text("${c.unread}") }
                    }
                }
                HorizontalDivider(color = MaterialTheme.colorScheme.surfaceVariant)
            }
        }
    }
    if (writing) {
        var to by remember { mutableStateOf("") }
        AlertDialog(
            { writing = false }, title = { Text("New message") },
            text = { OutlinedTextField(to, { to = it }, label = { Text("Phone number") }, singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone)) },
            confirmButton = { TextButton({ writing = false; open(to.trim()) }, enabled = to.count { it.isDigit() } >= 3) { Text("Continue") } },
            dismissButton = { TextButton({ writing = false }) { Text("Cancel") } },
        )
    }
}

@Composable
private fun Thread(address: String, draft: String, back: () -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val messages by watched(emptyList<Message>()) { messages(address) }
    val sims = remember { context.sims() }
    var picked by remember { mutableStateOf<Int?>(null) }
    val sub = picked ?: messages.firstOrNull { m -> sims.any { it.sub == m.sub } }?.sub ?: sims.firstOrNull()?.sub
    var text by rememberSaveable(address, draft) { mutableStateOf(draft) }
    var delete by remember { mutableStateOf(false) }
    LaunchedEffect(messages) { withContext(Dispatchers.IO) { runCatching { context.markRead(address) } } }
    Column(Modifier.fillMaxSize().safeDrawingPadding()) {
        Row(Modifier.fillMaxWidth().padding(6.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(back) { Icon(painterResource(R.drawable.ic_back), "Back") }
            Text(address, Modifier.weight(1f), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            if (messages.isNotEmpty() && context.isDefaultSmsApp()) IconButton({ delete = true }) { Icon(painterResource(R.drawable.ic_delete), "Delete conversation") }
        }
        LazyColumn(Modifier.weight(1f).fillMaxWidth(), reverseLayout = true, contentPadding = PaddingValues(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            items(messages, { it.id }) { m ->
                Column(Modifier.fillMaxWidth(), horizontalAlignment = if (m.mine) Alignment.End else Alignment.Start) {
                    SelectionContainer {
                        Text(
                            m.body, Modifier.widthIn(max = 300.dp).clip(if (m.mine) RoundedCornerShape(18.dp, 18.dp, 4.dp, 18.dp) else RoundedCornerShape(18.dp, 18.dp, 18.dp, 4.dp))
                                .background(if (m.mine) Navy else MaterialTheme.colorScheme.surfaceContainer).padding(14.dp, 10.dp),
                            color = if (m.mine) Color.White else MaterialTheme.colorScheme.onSurface,
                        )
                    }
                    Text(listOf(ago(m.date), m.state).filter { it.isNotEmpty() }.joinToString(", "), style = MaterialTheme.typography.bodySmall,
                        color = if (m.state == "Not sent") MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
        if (sims.size > 1)
            Row(Modifier.padding(horizontal = 14.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                sims.forEach { FilterChip(it.sub == sub, { picked = it.sub }, { Text(it.operator) }) }
            }
        Row(Modifier.padding(12.dp), verticalAlignment = Alignment.Bottom) {
            OutlinedTextField(text, { text = it }, Modifier.weight(1f), placeholder = { Text("Write a message") }, maxLines = 5, shape = RoundedCornerShape(24.dp))
            Spacer(Modifier.width(8.dp))
            FilledIconButton(
                {
                    val body = text.trim()
                    text = ""
                    scope.launch {
                        runCatching { withContext(Dispatchers.IO) { context.sendChat(address, body, sub!!) } }
                            .onFailure { text = body; context.say("Not sent. Check the SIM card and SMS permission.") }
                    }
                },
                Modifier.size(56.dp), enabled = text.isNotBlank() && sub != null,
            ) { Icon(painterResource(R.drawable.ic_send), "Send") }
        }
    }
    if (delete)
        AlertDialog(
            { delete = false }, title = { Text("Delete this conversation?") }, text = { Text("Its messages are removed from this phone.") },
            confirmButton = { TextButton({ delete = false; scope.launch { withContext(Dispatchers.IO) { context.deleteChat(address) }; back() } }) { Text("Delete") } },
            dismissButton = { TextButton({ delete = false }) { Text("Cancel") } },
        )
}
