package et.lalasms

import org.junit.Assert.assertEquals
import org.junit.Test

class SegmentTest {
    private val ok = Segment(true)
    private val received = Segment(true, true)

    @Test
    fun finalCallbackDoesNotSettleEarlierParts() {
        assertEquals(Outcome.PENDING, aggregate(listOf(Segment(), ok)))
        assertEquals(Outcome.PARTIAL, aggregate(listOf(ok, Segment(false), ok)))
        assertEquals(Outcome.UNCONFIRMED, aggregate(listOf(Segment(), ok), true))
    }

    @Test
    fun deliveryNeedsAllParts() {
        assertEquals(Outcome.SENT, aggregate(listOf(received, ok), true))
        assertEquals(Outcome.DELIVERED, aggregate(listOf(received, received)))
        assertEquals(Outcome.DELIVERY_FAILED, aggregate(listOf(received, Segment(true, false))))
        assertEquals(Outcome.UNCONFIRMED, aggregate(listOf(Segment(false, true))))
        assertEquals(Outcome.FAILED, aggregate(listOf(Segment(false))))
    }
}
