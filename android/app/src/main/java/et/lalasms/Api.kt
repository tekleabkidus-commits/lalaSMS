package et.lalasms

import android.annotation.SuppressLint
import android.content.Context
import android.os.Build
import android.provider.Settings
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.spec.GCMParameterSpec
import org.json.JSONObject

class Refused(val status: Int, message: String) : IOException(message)

fun Context.prefs() = getSharedPreferences("lalasms", Context.MODE_PRIVATE)!!

/** Talks to the back office. The phone's key is kept encrypted by Android. */
class Api(private val context: Context) {
    private val prefs = context.prefs()

    val connected get() = prefs.contains("key")
    val server get() = prefs.getString("server", null) ?: BuildConfig.SERVER

    private fun cipher(mode: Int, iv: ByteArray? = null): Cipher {
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val key =
            store.getKey("LalaSMS", null)
                ?: KeyGenerator.getInstance("AES", "AndroidKeyStore").run {
                    init(
                        KeyGenParameterSpec.Builder("LalaSMS", KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                            .setBlockModes("GCM").setEncryptionPaddings("NoPadding").build()
                    )
                    generateKey()
                }
        return Cipher.getInstance("AES/GCM/NoPadding").apply {
            if (iv == null) init(mode, key) else init(mode, key, GCMParameterSpec(128, iv))
        }
    }

    private fun token(): String {
        val saved = Base64.decode(prefs.getString("key", null) ?: throw Refused(401, "Not connected"), Base64.NO_WRAP)
        return String(cipher(Cipher.DECRYPT_MODE, saved.copyOf(12)).doFinal(saved, 12, saved.size - 12))
    }

    private fun post(host: String, path: String, data: JSONObject, token: String?): JSONObject {
        val url = URL("$host/api/phone/$path")
        if (url.protocol != "https" && !BuildConfig.TEST_SERVER) throw IOException("The server address must start with https://")
        val c = url.openConnection() as HttpURLConnection
        try {
            c.instanceFollowRedirects = false
            c.connectTimeout = 10_000
            c.readTimeout = 20_000
            c.requestMethod = "POST"
            c.doOutput = true
            c.setRequestProperty("Content-Type", "application/json")
            c.setRequestProperty("Accept", "application/json")
            token?.let { c.setRequestProperty("Authorization", "Bearer $it") }
            c.outputStream.use { it.write(data.toString().toByteArray()) }
            val status = c.responseCode
            val text = (if (status < 400) c.inputStream else c.errorStream)?.bufferedReader()?.use { it.readText() }.orEmpty()
            val body = runCatching { JSONObject(text) }.getOrNull()
            if (status != 200 || body == null) throw Refused(status, body?.optString("message").orEmpty().ifBlank { "The server did not answer correctly ($status)." })
            return body
        } finally {
            c.disconnect()
        }
    }

    @SuppressLint("HardwareIds")
    fun connect(host: String, username: String, password: String) {
        val typed = host.trim().trimEnd('/')
        val address = if ("://" in typed) typed else "https://$typed"
        val model = if (Build.MODEL.startsWith(Build.MANUFACTURER, true)) Build.MODEL else "${Build.MANUFACTURER.replaceFirstChar(Char::uppercase)} ${Build.MODEL}"
        val result =
            post(
                address, "connect",
                JSONObject().put("username", username.trim()).put("password", password.trim()).put("model", model.take(100))
                    .put("install", "android-" + Settings.Secure.getString(context.contentResolver, Settings.Secure.ANDROID_ID)),
                null,
            )
        val c = cipher(Cipher.ENCRYPT_MODE)
        val sealed = c.iv + c.doFinal(result.getString("token").toByteArray())
        Jobs(context).clear()
        prefs.edit().putString("server", address).putString("account", result.getString("account")).putString("name", model)
            .putBoolean("pause", false).putString("key", Base64.encodeToString(sealed, Base64.NO_WRAP)).commit()
    }

    fun sync(data: JSONObject) = post(server, "sync", data, token())

    fun stop(phone: String) = post(server, "stop", JSONObject().put("phone", phone), token())

    fun disconnect() {
        runCatching { post(server, "disconnect", JSONObject(), token()) }.onFailure { if (it !is Refused || it.status != 401) throw it }
        forget()
    }

    fun forget() {
        prefs.edit().remove("key").remove("account").commit()
        Jobs(context).clear()
    }
}
