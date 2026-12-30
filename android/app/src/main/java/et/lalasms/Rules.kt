package et.lalasms

/** Plain decisions with no Android in them, so they can be tested directly. */
object Rules {
    /** Android lets an app that is not the default SMS app send about 30 parts a minute. Stay just under it. */
    const val LIMITED_PARTS = 28
    const val LIMITED_WINDOW = 61_000L
    /** Give up waiting for the network's answer after this long. */
    const val NO_ANSWER = 90_000L
    /** Texts handed to one SIM that are still waiting for an answer. */
    const val IN_FLIGHT = 4

    private val stopWords = setOf("STOP", "STOPALL", "UNSUBSCRIBE", "አቁም", "ይቁም")

    /** Only a message that is nothing but the word counts, so normal chats never block anyone. */
    fun isStop(body: String) = body.trim().trimEnd('.', '!').uppercase() in stopWords

    /** null while some parts are still unanswered. */
    fun outcome(parts: Int, ok: Int, bad: Int): String? =
        when {
            ok + bad < parts -> null
            bad == 0 -> "sent"
            ok == 0 -> "failed"
            else -> "partial"
        }

    fun problem(allowed: Boolean, airplane: Boolean, battery: Int, charging: Boolean, celsius: Double): String? =
        when {
            !allowed -> "Allow SMS in the LalaSMS app"
            airplane -> "Airplane mode is on"
            battery <= 5 && !charging -> "Battery is almost empty"
            celsius >= 50 -> "The phone is too hot"
            else -> null
        }
}

/** Spaces out the texts of one SIM evenly over each minute. */
class Pace {
    private var next = 0L

    fun wait(now: Long) = (next - now).coerceAtLeast(0)

    fun used(now: Long, parts: Int, perMinute: Int) {
        next = maxOf(now, next) + 60_000L * parts / perMinute.coerceAtLeast(1)
    }
}

/** Never more than [limit] parts in any [window]. */
class Limit(private val limit: Int = Rules.LIMITED_PARTS, private val window: Long = Rules.LIMITED_WINDOW) {
    private val used = ArrayDeque<Pair<Long, Int>>()

    @Synchronized
    fun take(now: Long, parts: Int): Boolean {
        while (used.isNotEmpty() && now - used.first().first >= window) used.removeFirst()
        if (used.isNotEmpty() && used.sumOf { it.second } + parts > limit) return false
        used.addLast(now to parts)
        return true
    }
}
