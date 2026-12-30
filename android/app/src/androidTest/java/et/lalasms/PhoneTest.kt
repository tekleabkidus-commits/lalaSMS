package et.lalasms

import android.os.SystemClock
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.Assert.*
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class PhoneTest {
    private val context = InstrumentationRegistry.getInstrumentation().targetContext

    @Test
    fun aTextCanOnlyBeStartedOnce() {
        val jobs = Jobs(context)
        jobs.clear()
        val job = Job(1, "a", 1, "+251911000001", "Hi", SystemClock.elapsedRealtime())
        jobs.add(job)
        jobs.add(job)
        assertTrue(jobs.start(job, 2))
        assertFalse(jobs.start(job, 2))
        assertNull(jobs.next(1))
        jobs.answer(1, "a", 0, -1, null)
        jobs.answer(1, "a", 0, -1, null)
        assertEquals(0, jobs.reports("done", 9).size)
        jobs.answer(1, "a", 1, -1, null)
        assertEquals("sent", jobs.reports("done", 9).single().result)
        jobs.reported(jobs.reports("done", 9))
        assertEquals(0, jobs.waiting())
    }

    @Test
    fun afterARestartWaitingTextsAreHandedBack() {
        val jobs = Jobs(context)
        jobs.clear()
        jobs.add(Job(1, "a", 1, "+251911000001", "Hi", SystemClock.elapsedRealtime()))
        jobs.add(Job(2, "a", 1, "+251911000002", "Hi", SystemClock.elapsedRealtime()))
        jobs.start(jobs.next(1)!!, 1)
        jobs.recover()
        assertNull(jobs.next(1))
        assertEquals(1, jobs.reports("released", 9).size)
        assertEquals(1, jobs.inFlight(1))
        jobs.clear()
    }

    /** Used by e2e.sh: signs in like a person would, then leaves the app running. */
    @Test
    fun connectToServer() {
        val args = InstrumentationRegistry.getArguments()
        assumeTrue(args.getString("username") != null)
        val api = Api(context)
        val wrong = runCatching { api.connect(args.getString("server")!!, args.getString("username")!!, "wrong") }.exceptionOrNull()
        assertEquals("Wrong username or password.", wrong?.message)
        api.connect(args.getString("server")!!, args.getString("username")!!, args.getString("password")!!)
        assertTrue(api.connected)
    }
}
