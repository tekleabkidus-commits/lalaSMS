package et.lalasms

import android.Manifest
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.*
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.*
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import androidx.work.*
import kotlinx.coroutines.*
import java.util.concurrent.TimeUnit

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContent {
            MaterialTheme(colorScheme = if(isSystemInDarkTheme()) darkColorScheme() else lightColorScheme()) {
                Surface(Modifier.fillMaxSize()) { Console() }
            }
        }
    }
    @Composable
    private fun Console() {
        val sync = remember { Sync(applicationContext) }
        val prefs = sync.prefs
        var host by remember { mutableStateOf(prefs.getString("host","")!!) }
        var previewText by remember { mutableStateOf("") }
        var code by remember { mutableStateOf("") }
        var busy by remember { mutableStateOf(false) }
        var status by remember { mutableStateOf("Offline") }
        var paired by remember { mutableStateOf(prefs.contains("key")) }
        var paused by remember { mutableStateOf(prefs.getBoolean("pause",true)) }
        var health by remember { mutableStateOf(sync.health()) }
        var recent by remember { mutableStateOf(listOf<String>()) }
        var counts by remember { mutableStateOf(mapOf<String,Int>()) }
        val scope = rememberCoroutineScope()
        val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { health = sync.health() }
        suspend fun connect() {
            busy = true
            status = "Connecting…"
            status = try {
                withContext(Dispatchers.IO) {
                    if (!paired) sync.enroll(host.trim().trimEnd('/'),code.trim())
                    sync.heartbeat()
                }
                "Connected"
            } catch (_: Exception) { "Sync failed · check server and enrollment" }
            paired = prefs.contains("key")
            code = ""
            busy = false
            health = sync.health()
            counts = withContext(Dispatchers.IO) { Journal(applicationContext).use { it.counts() } }
            recent = withContext(Dispatchers.IO) {
                Journal(applicationContext).use { it.record(status); it.recent() }
            }
        }
        LaunchedEffect(paired) {
            counts = withContext(Dispatchers.IO) { Journal(applicationContext).use { it.recover(); it.counts() } }
            if (paired) {
                WorkManager.getInstance(applicationContext).enqueueUniquePeriodicWork("heartbeat",
                    ExistingPeriodicWorkPolicy.KEEP,PeriodicWorkRequestBuilder<Monitor>(15,TimeUnit.MINUTES)
                        .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()).build())
                while (true) { if(!busy) connect(); delay(60000) }
            }
        }
        Column(Modifier.safeDrawingPadding().verticalScroll(rememberScrollState()).padding(22.dp),
            verticalArrangement = Arrangement.spacedBy(14.dp)) {
            Text("LalaSMS",style=MaterialTheme.typography.headlineLarge)
            Text("Gateway v${BuildConfig.VERSION_NAME} · Simulation only",color=MaterialTheme.colorScheme.primary)
            Text(status)
            prefs.getString("notice",null)?.let { Text(it) }
            if (!paired) {
                OutlinedTextField(host,{ host=it },label={ Text("HTTPS server") },singleLine=true)
                OutlinedTextField(code,{ code=it },label={ Text("Activation code") },singleLine=true,visualTransformation=PasswordVisualTransformation())
            } else {
                Text("${prefs.getString("name","")} · $host")
                Text("Server pause: ${prefs.getBoolean("remote",true)}")
                Text("Last sync: ${prefs.getString("last","Never")}")
                Button(onClick={ paused=!paused; prefs.edit().putBoolean("pause",paused).apply() }) {
                    Text(if(paused) "Resume locally" else "Emergency pause")
                }
            }
            Button(enabled=!busy && (paired || (host.startsWith("https://") && code.length==32)),onClick={ scope.launch { connect() } }) {
                Text(if(paired) "Sync now" else "Enroll device")
            }
            HorizontalDivider()
            Text("Battery ${health.getInt("battery")}% · ${health.getDouble("temperature")} °C · Charging ${health.getBoolean("charging")}")
            OutlinedButton(onClick={ permission.launch(Manifest.permission.READ_PHONE_STATE) }) { Text("Discover SIMs") }
            val sims = health.getJSONArray("sims")
            if (sims.length()>0) OutlinedTextField(previewText,{ previewText=it.take(1600) },label={ Text("Segment preview only") })
            repeat(sims.length()) {
                val sim = sims.getJSONObject(it)
                val subscription = sim.getInt("subscription")
                val signal = sync.signal(subscription)
                if (signal != null) Text("Signal: $signal/4")
                if (previewText.isNotEmpty()) {
                    val parts = runCatching { sync.preview(subscription,previewText) }.getOrNull()
                    Text("Segments: ${parts ?: "Unavailable"}")
                }
                Text("Slot ${sim.getInt("slot")+1} · ${sim.getString("operator")} · #${sim.getInt("subscription")}")
            }
            Text("Simulation journal",style=MaterialTheme.typography.titleLarge)
            for(state in listOf("accepted","dispatching","sent","delivered","failed","unconfirmed")) Text("$state   ${counts[state] ?: 0}")
            recent.forEach { Text(it) }
        }
    }
}
