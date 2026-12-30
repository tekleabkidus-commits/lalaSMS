package et.lalasms

import org.junit.Assert.*
import org.junit.Test

class RulesTest {
    @Test
    fun partsDecideTheResult() {
        assertNull(Rules.outcome(3, 2, 0))
        assertEquals("sent", Rules.outcome(3, 3, 0))
        assertEquals("failed", Rules.outcome(2, 0, 2))
        assertEquals("partial", Rules.outcome(2, 1, 1))
    }

    @Test
    fun onlyAPlainStopCounts() {
        assertTrue(Rules.isStop(" stop. "))
        assertTrue(Rules.isStop("አቁም"))
        assertFalse(Rules.isStop("Stop by my house"))
        assertFalse(Rules.isStop("End of month"))
    }

    @Test
    fun paceSpreadsTextsOverTheMinute() {
        val p = Pace()
        var now = 0L
        repeat(20) {
            now += p.wait(now)
            p.used(now, 1, 20)
        }
        assertEquals(57_000L, now)
        p.used(now, 3, 20)
        assertTrue(p.wait(now) >= 9_000)
    }

    @Test
    fun neverMoreThanAndroidAllowsWithoutTheDefaultRole() {
        val limit = Limit()
        assertEquals(28, (0 until 60).count { limit.take(it * 100L, 1) })
        assertFalse(limit.take(60_000, 1))
        assertTrue(limit.take(61_000, 1))
        assertTrue("A very long text must still be possible", Limit().take(0, 40))
    }

    @Test
    fun problemsStopThePhone() {
        assertNull(Rules.problem(true, false, 4, true, 30.0))
        assertNotNull(Rules.problem(true, false, 4, false, 30.0))
        assertNotNull(Rules.problem(true, true, 80, true, 30.0))
        assertNotNull(Rules.problem(false, false, 80, true, 30.0))
    }
}
