package et.lalasms
import org.junit.Assert.assertEquals
import org.junit.Test
class RecoveryTest {
    @Test fun uncertainIsNeverRequeued() {
        assertEquals("unconfirmed", recovery("dispatching"))
        for (state in listOf("accepted","unconfirmed","sent","delivered","failed")) assertEquals(state,recovery(state))
    }
}
