package et.lalasms

enum class Outcome {
    PENDING,
    SENT,
    FAILED,
    PARTIAL,
    DELIVERED,
    DELIVERY_FAILED,
    UNCONFIRMED,
}

data class Segment(val sent: Boolean? = null, val delivered: Boolean? = null)

fun aggregate(parts: List<Segment>, expired: Boolean = false): Outcome {
    require(parts.isNotEmpty())
    val failed = parts.count { it.sent == false }
    if (parts.any { it.sent == false && it.delivered == true }) return Outcome.UNCONFIRMED
    if (failed == parts.size) return Outcome.FAILED
    if (failed > 0 && parts.any { it.sent == true }) return Outcome.PARTIAL
    if (parts.any { it.sent == null }) return if (expired) Outcome.UNCONFIRMED else Outcome.PENDING
    if (parts.any { it.delivered == false }) return Outcome.DELIVERY_FAILED
    return if (parts.all { it.delivered == true }) Outcome.DELIVERED else Outcome.SENT
}
