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
}
