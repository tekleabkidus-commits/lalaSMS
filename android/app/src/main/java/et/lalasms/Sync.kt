package et.lalasms

import android.Manifest
import android.annotation.SuppressLint
import android.content.*
import android.content.pm.PackageManager
import android.os.BatteryManager
import android.security.keystore.*
import android.telephony.SubscriptionManager
import android.util.Base64
import androidx.work.*
import org.json.*
import java.net.URL
import java.security.KeyStore
import java.util.Date
import javax.crypto.*
import javax.crypto.spec.GCMParameterSpec
import javax.net.ssl.HttpsURLConnection

class Sync(private val context: Context) {
    val prefs = context.getSharedPreferences("gateway",Context.MODE_PRIVATE)
    private fun cipher(mode: Int, iv: ByteArray? = null): Cipher {
        val alias = "LalaSMS"
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val key = store.getKey(alias,null) ?: KeyGenerator.getInstance("AES","AndroidKeyStore").run {
            init(KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes("GCM").setEncryptionPaddings("NoPadding").build())
            generateKey()
        }
        return Cipher.getInstance("AES/GCM/NoPadding").apply {
            if (iv == null) init(mode,key) else init(mode,key,GCMParameterSpec(128,iv))
        }
    }
    private fun post(host: String, path: String, data: JSONObject, token: String? = null): JSONObject {
        val url = URL("$host/api/gateway/$path")
        require(url.protocol == "https" && url.userInfo == null && url.query == null && url.ref == null)
        val c = url.openConnection() as HttpsURLConnection
        return try {
            c.instanceFollowRedirects = false
            c.connectTimeout = 10000
            c.readTimeout = 15000
            c.requestMethod = "POST"
            c.setRequestProperty("Content-Type","application/json")
            c.setRequestProperty("Accept","application/json")
            if (token != null) c.setRequestProperty("Authorization","Bearer $token")
            c.doOutput = true
            c.outputStream.use { it.write(data.toString().toByteArray()) }
            check(c.responseCode == 200)
            JSONObject(c.inputStream.bufferedReader().use { it.readText() })
        } finally { c.disconnect() }
    }
    fun enroll(host: String, code: String) {
        val result = post(host,"enroll",JSONObject().put("code",code))
        val c = cipher(Cipher.ENCRYPT_MODE)
        val encrypted = c.doFinal(result.getString("credential").toByteArray())
        check(prefs.edit().putString("host",host).putString("name",result.getString("name"))
            .putString("key",Base64.encodeToString(c.iv+encrypted,Base64.NO_WRAP)).commit())
    }
    @SuppressLint("MissingPermission")
    fun health(): JSONObject {
        val battery = context.registerReceiver(null,IntentFilter(Intent.ACTION_BATTERY_CHANGED))
        val sims = JSONArray()
        if (context.checkSelfPermission(Manifest.permission.READ_PHONE_STATE)==PackageManager.PERMISSION_GRANTED) {
            context.getSystemService(SubscriptionManager::class.java)?.activeSubscriptionInfoList?.forEach {
                sims.put(JSONObject().put("operator",it.carrierName.toString().ifBlank { "Unknown" })
                    .put("subscription",it.subscriptionId).put("slot",it.simSlotIndex))
            }
        }
        return JSONObject().put("sims",sims).put("version",BuildConfig.VERSION_NAME)
            .put("battery",context.getSystemService(BatteryManager::class.java).getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY).coerceIn(0,100))
            .put("temperature",(battery?.getIntExtra(BatteryManager.EXTRA_TEMPERATURE,0) ?: 0)/10.0)
            .put("charging",context.getSystemService(BatteryManager::class.java).isCharging)
            .put("local_pause",prefs.getBoolean("pause",true))
    }
    // Android segment preview uses the selected subscription and never submits a message.
    @Suppress("DEPRECATION")
    fun preview(subscription: Int, body: String): Int {
        val manager = if (android.os.Build.VERSION.SDK_INT >= 31)
            context.getSystemService(android.telephony.SmsManager::class.java).createForSubscriptionId(subscription)
        else android.telephony.SmsManager.getSmsManagerForSubscriptionId(subscription)
        return manager.divideMessage(body).size
    }
    @SuppressLint("MissingPermission")
    fun signal(subscription: Int): Int? = runCatching {
        context.getSystemService(android.telephony.TelephonyManager::class.java)
            .createForSubscriptionId(subscription).signalStrength?.level
    }.getOrNull()
    fun authorized(path:String, data:JSONObject):JSONObject {
        val bytes = Base64.decode(prefs.getString("key",null)!!,Base64.NO_WRAP)
        val key = cipher(Cipher.DECRYPT_MODE,bytes.copyOf(12)).doFinal(bytes,12,bytes.size-12)
        return post(prefs.getString("host",null)!!,path,data,String(key))
    }
    fun heartbeat() {
        val result = authorized("heartbeat",health())
        check(!result.getBoolean("live_sms"))
        val history = result.getJSONArray("simulation_history")
        if (history.length()>0) {
            val events = Journal(context).use { journal -> journal.persist(history) }
            // If the network fails after commit, the server repeats unacknowledged events.
            authorized("journal",JSONObject().put("events",events))
        }
        val release = result.optJSONObject("release")
        val notice = if (release != null && release.getString("version") != BuildConfig.VERSION_NAME)
            "Published version " + release.getString("version") + " · SHA-256 " + release.getString("sha256")
        else null
        prefs.edit().putString("notice",notice).putBoolean("remote",result.getBoolean("paused")).putLong("lastAt",System.currentTimeMillis()).putString("last",Date().toString()).apply()
    }
}
class Monitor(context: Context, params: WorkerParameters): Worker(context,params) {
    override fun doWork(): Result {
        val sync = Sync(applicationContext)
        if(!sync.prefs.contains("key")) return Result.failure()
        val ok = runCatching { sync.heartbeat() }.isSuccess
        Journal(applicationContext).use { it.record("${Date()} · "+if(ok) "Connected" else "Sync failed") }
        return if(ok) Result.success() else Result.retry()
    }
}
