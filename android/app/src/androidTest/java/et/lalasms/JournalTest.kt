package et.lalasms
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.Assert.assertEquals
import org.junit.Test
class JournalTest {
    @Test fun reopenAfterDispatch() {
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        val name = "journal-test.db"
        context.deleteDatabase(name)
        Journal(context,name).use { it.accept("a"); it.transition("a","accepted","dispatching") }
        Journal(context,name).use { it.recover(); it.accept("a"); assertEquals(1,it.counts()["unconfirmed"]) }
    }
    @Test fun replayAfterLostAck() {
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        context.deleteDatabase("replay.db")
        val batch = org.json.JSONArray("""[{"event_id":1,"id":"a","state":"accepted"},{"event_id":2,"id":"a","state":"dispatching"}]""")
        Journal(context,"replay.db").use { it.persist(batch); it.reconcile("a","delivered") }
        Journal(context,"replay.db").use {
            assertEquals(2,it.persist(batch).length())
            assertEquals(mapOf("delivered" to 1),it.counts())
        }
    }
}
