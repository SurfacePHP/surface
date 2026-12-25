import android.app.Activity;
import android.bluetooth.BluetoothManager;
import android.content.Intent;
import android.hardware.biometrics.BiometricManager;
import android.hardware.biometrics.BiometricPrompt;
import android.net.Uri;
import android.location.Location;
import android.location.LocationManager;
import android.nfc.NfcAdapter;
import android.nfc.Tag;
import android.nfc.tech.Ndef;
import android.os.Handler;
import dev.surfacephp.app.SurfacePlugin;
import dev.surfacephp.plugins.biometrics.BiometricsPlugin;
import dev.surfacephp.plugins.ble.Ble;
import dev.surfacephp.plugins.calendar.Calendar;
import dev.surfacephp.plugins.camera.CameraPlugin;
import dev.surfacephp.plugins.contacts.Contacts;
import dev.surfacephp.plugins.files.Files;
import dev.surfacephp.plugins.location.LocationPlugin;
import dev.surfacephp.plugins.nfc.Nfc;
import dev.surfacephp.plugins.notifications.NotificationsPlugin;
import dev.surfacephp.plugins.permissions.Permissions;
import dev.surfacephp.plugins.scanner.QrScanner;
import dev.surfacephp.plugins.secure_storage.SecureStorage;
import dev.surfacephp.plugins.text_to_speech.TextToSpeech;
import java.io.ByteArrayInputStream;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;
import java.util.function.Consumer;
import org.json.JSONObject;

import static android.speech.tts.TextToSpeech.last;

/** No radio, microphone, contacts, voice, camera or accounts. See android-actions.php for AVD coverage. */
public final class AndroidCallbacks {
    private static final String CAMERA = "android.permission.CAMERA";
    private static Activity host;
    private static LocationManager location;
    private static NfcAdapter radio;
    private static int failed, started, completed;
    private interface Scenario { void run() throws Exception; }

    private static void scenario(String label, Scenario action) {
        Handler.reset();
        host = new Activity();
        BiometricPrompt.last = null;
        BiometricPrompt.fail = false;
        radio = NfcAdapter.current = new NfcAdapter();
        location = new LocationManager();
        host.services.put(LocationManager.class, location);
        host.services.put(BluetoothManager.class, new BluetoothManager());
        int outstanding = started - completed;
        try {
            action.run();
            Handler.idle();
            assert host.current == null : "Listener retained";
            assert radio.listener == null : "Reader retained";
            assert started - completed == outstanding : "Lost callback";
            System.out.println("PASS " + label);
        } catch (Throwable e) {
            failed++;
            System.out.println("FAIL " + label);
            e.printStackTrace(System.out);
        }
    }

    private static class Reply implements Consumer<JSONObject> {
        volatile JSONObject result;
        private final CountDownLatch delivered = new CountDownLatch(1);
        @Override public synchronized void accept(JSONObject value) {
            assert result == null && value != null : "Repeated or null reply";
            result = value;
            ++completed;
            delivered.countDown();
        }
        Reply await() throws InterruptedException {
            assert delivered.await(3, TimeUnit.SECONDS) : "No reply from storage worker";
            return this;
        }
        void pending() { assert result == null : "Unexpected early reply " + result; }
        void error(String expected) {
            assert result != null && Boolean.FALSE.equals(result.opt("ok")) && !result.has("value")
                && result.optString("error").contains(expected) : "Expected " + expected + " in " + result;
        }
        Object value() {
            assert result != null && Boolean.TRUE.equals(result.opt("ok")) && result.has("value")
                && !result.has("error") : "Missing result in " + result;
            return result.opt("value");
        }
    }

    private static Reply call(SurfacePlugin plugin, String operation, Object... args) throws Exception {
        JSONObject data = new JSONObject();
        for (int i = 0; i < args.length; i += 2) data.put((String)args[i], args[i + 1]);
        Reply reply = new Reply();
        ++started;
        plugin.call(host, operation, data, reply);
        return reply;
    }

    private static void destroy(SurfacePlugin plugin) {
        plugin.onHostDestroyed();
        plugin.onHostDestroyed();
    }

    private static Reply authenticate(SurfacePlugin plugin) throws Exception {
        return call(plugin, "authenticate", "title", "Unlock");
    }

    private static void biometricAvailability() throws Exception {
        SurfacePlugin plugin = new BiometricsPlugin();
        BiometricManager manager = new BiometricManager();
        assert call(plugin, "isAvailable").value().equals(false);
        authenticate(plugin).error("unavailable");
        host.services.put(BiometricManager.class, manager);
        for (int status : new int[] {BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE,
                BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE, BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED}) {
            manager.status = status;
            assert call(plugin, "isAvailable").value().equals(false);
            authenticate(plugin).error("unavailable");
        }
        assert BiometricPrompt.last == null;
        manager.status = BiometricManager.BIOMETRIC_SUCCESS;
        assert call(plugin, "isAvailable").value().equals(true);
        for (int code : new int[] {BiometricPrompt.BIOMETRIC_ERROR_LOCKOUT,
                BiometricPrompt.BIOMETRIC_ERROR_LOCKOUT_PERMANENT, BiometricPrompt.BIOMETRIC_ERROR_HW_UNAVAILABLE}) {
            Reply reply = authenticate(plugin);
            reply.pending();
            BiometricPrompt.last.callback.onAuthenticationError(code, "Sensor unavailable");
            reply.error("(" + code + ")");
            BiometricPrompt.last.callback.onAuthenticationSucceeded(null);
            Handler.idle();
        }
    }

    private static void biometricErrors() throws Exception {
        SurfacePlugin plugin = new BiometricsPlugin();
        BiometricManager manager = new BiometricManager();
        host.services.put(BiometricManager.class, manager);
        for (Object title : new Object[]{23, "", "  ", "x\0y"}) {
            call(plugin, "authenticate", "title", title).error("title");
        }
        manager.fail = true;
        assert call(plugin, "isAvailable").value().equals(false);
        authenticate(plugin).error("unavailable");
        assert BiometricPrompt.last == null;
        manager.fail = false;
        Handler.rejectTimers = true;
        authenticate(plugin).error("Cannot open");
        assert BiometricPrompt.last == null;
        Handler.rejectTimers = false;
        BiometricPrompt.fail = true;
        authenticate(plugin).error("Cannot open");
        BiometricPrompt old = BiometricPrompt.last;
        assert old.signal.isCanceled();
        BiometricPrompt.fail = false;
        Reply retry = authenticate(plugin);
        old.negative.onClick(null, -2);
        old.callback.onAuthenticationSucceeded(new BiometricPrompt.AuthenticationResult());
        retry.pending();
        BiometricPrompt.last.callback.onAuthenticationSucceeded(null);
        retry.error("failed");
        destroy(plugin);
    }

    private static void biometricCancellation() throws Exception {
        SurfacePlugin plugin = new BiometricsPlugin();
        host.services.put(BiometricManager.class, new BiometricManager());
        for (int code : new int[] {BiometricPrompt.BIOMETRIC_ERROR_USER_CANCELED,
                BiometricPrompt.BIOMETRIC_ERROR_CANCELED}) {
            Reply reply = authenticate(plugin);
            BiometricPrompt.last.callback.onAuthenticationError(code, "Cancelled");
            assert reply.value().equals(false);
        }
        Reply reply = authenticate(plugin);
        BiometricPrompt prompt = BiometricPrompt.last;
        prompt.negative.onClick(null, -2);
        assert reply.value().equals(false) && prompt.signal.isCanceled();
        prompt.negative.onClick(null, -2);
        prompt.callback.onAuthenticationError(BiometricPrompt.BIOMETRIC_ERROR_CANCELED, "Cancelled");
    }

    private static void biometricRetry() throws Exception {
        SurfacePlugin plugin = new BiometricsPlugin();
        host.services.put(BiometricManager.class, new BiometricManager());
        Reply first = authenticate(plugin);
        BiometricPrompt old = BiometricPrompt.last;
        old.callback.onAuthenticationFailed();
        authenticate(plugin).error("pending");
        assert BiometricPrompt.last == old && !old.signal.isCanceled();
        first.pending();
        Handler.fire(60_000);
        first.error("timed out");
        assert old.signal.isCanceled();
        Reply retry = authenticate(plugin);
        old.callback.onAuthenticationSucceeded(null);
        old.callback.onAuthenticationError(BiometricPrompt.BIOMETRIC_ERROR_CANCELED, "Late");
        retry.pending();
        assert !BiometricPrompt.last.signal.isCanceled();
        BiometricPrompt.last.callback.onAuthenticationSucceeded(new BiometricPrompt.AuthenticationResult());
        assert retry.value().equals(true);
    }

    private static void biometricLifecycle(boolean teardown) throws Exception {
        SurfacePlugin plugin = new BiometricsPlugin();
        host.services.put(BiometricManager.class, new BiometricManager());
        Reply reply = authenticate(plugin);
        BiometricPrompt prompt = BiometricPrompt.last;
        reply.pending();
        if (teardown) destroy(plugin);
        else {
            plugin.onHostStopped();
            plugin.onHostStopped();
        }
        assert prompt.signal.isCanceled();
        assert reply.value().equals(false);
        Handler.idle();
        prompt.callback.onAuthenticationSucceeded(null);
        prompt.callback.onAuthenticationError(BiometricPrompt.BIOMETRIC_ERROR_CANCELED, "Late");
        if (!teardown) {
            Reply retry = authenticate(plugin);
            BiometricPrompt.last.callback.onAuthenticationSucceeded(new BiometricPrompt.AuthenticationResult());
            assert retry.value().equals(true);
            destroy(plugin);
        }
    }

    private static void settings(SurfacePlugin plugin) throws Exception {
        Reply first = call(plugin, "requestEnable");
        int code = host.code;
        first.pending();
        plugin.onHostStopped(); // The system settings activity covers the caller.
        first.pending();
        Handler.fire(120_000);
        first.error("timed out");
        Reply next = call(plugin, "requestEnable");
        assert host.code != code;
        plugin.onActivityResult(code, -1, null);
        next.pending();
        location.enabled = radio.enabled = true;
        plugin.onActivityResult(host.code, -1, null);
        assert next.value().equals(true);
        location.enabled = radio.enabled = false;
        Reply interrupted = call(plugin, "requestEnable");
        destroy(plugin);
        interrupted.error("destroyed");
        plugin.onActivityResult(host.code, -1, null);
    }

    private static void permission(SurfacePlugin plugin, String op, Object... args) throws Exception {
        Reply first = call(plugin, op, args);
        first.pending();
        int code = host.code;
        Handler.fire(120_000);
        first.error("timed out");
        Reply next = call(plugin, op, args);
        assert host.code != code;
        plugin.onRequestPermissionsResult(code, host.permissions, new int[]{0});
        next.pending();
        destroy(plugin);
        assert next.result != null : "Lost permission callback";
        plugin.onRequestPermissionsResult(host.code, host.permissions, new int[]{-1});
    }

    private static void external(SurfacePlugin plugin, String op, Object expected, Object... args) throws Exception {
        Reply first = call(plugin, op, args);
        first.pending();
        int code = host.code;
        plugin.onHostStopped();
        first.pending();
        Handler.fire(240_000);
        first.error("timed out");
        Reply next = call(plugin, op, args);
        assert host.code != code;
        plugin.onActivityResult(code, 0, null);
        next.pending();
        plugin.onActivityResult(host.code, 0, null);
        assert expected.equals(next.value());
        Reply last = call(plugin, op, args);
        destroy(plugin);
        assert last.result != null : "No reply on teardown";
        plugin.onActivityResult(host.code, -1, null);
    }

    private static void position() throws Exception {
        LocationPlugin plugin = new LocationPlugin();
        location.enabled = true;
        host.granted.add("android.permission.ACCESS_COARSE_LOCATION");
        Reply request = call(plugin, "current");
        Consumer<Location> old = location.receive;
        Handler.fire(30_000);
        request.error("timed out");
        assert location.token.cancelled;
        for (int i = 0; i < 4; i++) {
            Reply invalid = call(plugin, "current");
            Location fix = new Location();
            if (i == 0) fix.lat = 92;
            if (i == 1) fix.lon = -182;
            if (i == 2) fix.time = -10;
            if (i == 3) fix.accuracy = -1;
            location.receive.accept(fix);
            invalid.error("Invalid location");
        }
        Reply fresh = call(plugin, "current");
        old.accept(null);
        fresh.pending();
        location.receive.accept(new Location());
        JSONObject coords = (JSONObject)fresh.value();
        assert coords.getDouble("latitude") == 10.5 && coords.getLong("timestamp") == 1724000000123L;
        Reply leave = call(plugin, "current");
        host.current.onActivityPaused(host);
        assert leave.value().equals(false) && location.token.cancelled;
        location.receive.accept(new Location());
        Reply shutdown = call(plugin, "current");
        destroy(plugin);
        assert shutdown.value().equals(false) && location.token.cancelled;
    }

    private static void ndef() throws Exception {
        radio.enabled = true;
        Nfc plugin = new Nfc();
        Reply timeout = call(plugin, "read");
        Handler.fire(30_000);
        timeout.error("No tag");
        Tag tag = new Tag();
        tag.connection = new Ndef();
        Reply write = call(plugin, "write", "text", "Hello Ω");
        radio.listener.onTagDiscovered(tag);
        Handler.next();
        Handler.next();
        assert write.value().equals(true) && tag.connection.writes == 1 && tag.connection.closed;
        Reply read = call(plugin, "read");
        radio.listener.onTagDiscovered(tag);
        Handler.next();
        Handler.next();
        assert read.value().equals("Hello Ω");
        for (boolean include : new boolean[]{false, true}) {
            Reply inspect = call(plugin, "inspect", "includeId", include);
            radio.listener.onTagDiscovered(tag);
            Handler.next();
            Handler.next();
            JSONObject metadata = (JSONObject)inspect.value();
            assert metadata.has("uid") == include && (!include || metadata.getString("uid").equals("01FA"));
            assert metadata.getInt("textBytes") == 8 && metadata.getString("kind").equals("text");
            assert !metadata.toString().contains("Hello");
        }
        tag.connection.locked = true;
        Reply locked = call(plugin, "write", "text", "test");
        radio.listener.onTagDiscovered(tag);
        Handler.next();
        Handler.next();
        locked.error("locked");
        assert tag.connection.writes == 1;
    }

    private static void interruptedNfc(boolean cancel) throws Exception {
        radio.enabled = true;
        Nfc plugin = new Nfc();
        Tag tag = new Tag();
        Ndef connection = tag.connection = new Ndef();
        connection.hold = true;
        Reply pending = call(plugin, "write", "text", "Never written");
        radio.listener.onTagDiscovered(tag);
        Handler.next();
        try {
            assert connection.entered.await(2, TimeUnit.SECONDS);
            if (cancel) {
                assert call(plugin, "cancel").value().equals(true);
                pending.error("cancelled");
            } else {
                Handler.fire(30_000);
                pending.error("timed out");
            }
            assert connection.closed;
            Reply retry = call(plugin, "read");
            Handler.next();
            retry.pending();
            plugin.onHostStopped();
            retry.error("cancelled");
            assert connection.writes == 0;
        } finally {
            connection.release.countDown();
        }
    }

    private static void speech() throws Exception {
        TextToSpeech plugin = new TextToSpeech();
        Object[] params = {"text", "Test", "language", "en-US", "rate", 1.0};
        Reply first = call(plugin, "speak", params);
        android.speech.tts.TextToSpeech old = last;
        Handler.fire(15_000);
        first.error("timed out");
        assert old.stopped && old.closed;
        Reply second = call(plugin, "speak", params);
        old.init.onInit(0);
        Handler.next();
        second.pending();
        last.init.onInit(0);
        Handler.next();
        assert second.value().equals(true) && last.calls == 1 && old.calls == 0;
        assert call(plugin, "isSpeaking").value().equals(true);
        plugin.onHostStopped();
        assert last.stopped && last.closed && call(plugin, "isSpeaking").value().equals(false);
        Reply third = call(plugin, "speak", params);
        last.failStop = true;
        destroy(plugin);
        third.error("interrupted");
        assert last.closed;
        last.init.onInit(0);
        Handler.next();
        assert last.calls == 0;
    }

    private static final class Stream extends ByteArrayInputStream {
        final CountDownLatch entered = new CountDownLatch(1), release = new CountDownLatch(1);
        volatile boolean closed;
        boolean hold;
        Stream() { super(new byte[]{65, 66, 67}); }
        @Override public int read(byte[] b) {
            if (hold) {
                entered.countDown();
                try { assert release.await(3, TimeUnit.SECONDS); }
                catch (InterruptedException ignored) { return -1; }
            }
            return super.read(b, 0, b.length);
        }
        @Override public void close() {
            assert !closed : "Descriptor closed twice";
            closed = true;
            release.countDown();
        }
    }

    private static JSONObject document(Files plugin, Stream stream, long size) throws Exception {
        host.resolver.input = stream;
        host.resolver.size = size;
        Reply selected = call(plugin, "open", "mimeType", "text/plain");
        plugin.onActivityResult(host.code, -1, new Intent("test", new Uri()));
        Handler.next();
        JSONObject meta = (JSONObject) selected.value();
        assert meta.getString("name").equals("Sample") && meta.getString("mimeType").equals("text/plain");
        assert size < 0 ? meta.isNull("size") : meta.getLong("size") == size;
        return meta;
    }

    private static Reply read(Files plugin, String id) throws Exception {
        Reply chunk = call(plugin, "read", "id", id);
        Handler.next();
        return chunk;
    }

    private static void streamSize() throws Exception {
        Files plugin = new Files();
        try {
            for (long size : new long[]{4, 2, -1, 3}) {
                Stream stream = new Stream();
                String id = document(plugin, stream, size).getString("id");
                call(plugin, "read", "id", "wrong").error("unknown");
                if (size != 2) {
                    JSONObject first = (JSONObject)read(plugin, id).value();
                    assert first.getString("base64").equals("QUJD") && !first.getBoolean("eof");
                }
                if (size == 2 || size == 4) read(plugin, id).error("Cannot read");
                else {
                    JSONObject eof = (JSONObject)read(plugin, id).value();
                    assert eof.getBoolean("eof") && eof.getString("base64").isEmpty();
                    Reply close = call(plugin, "close", "id", id);
                    Handler.next();
                    assert close.value().equals(true);
                }
                assert stream.closed;
                call(plugin, "close", "id", id).error("unknown");
            }
            assert host.resolver.closed == 4;
        } finally {
            destroy(plugin);
        }
    }

    private static void interruptedFile(boolean teardown) throws Exception {
        Files plugin = new Files();
        Stream old = new Stream(), stream = new Stream();
        try {
            String previous = document(plugin, old, 3).getString("id");
            String id = document(plugin, stream, 3).getString("id");
            assert old.closed && !id.equals(previous);
            call(plugin, "read", "id", previous).error("unknown");
            stream.hold = true;
            Reply pending = call(plugin, "read", "id", id);
            assert stream.entered.await(2, TimeUnit.SECONDS);
            call(plugin, "close", "id", id).error("in progress");
            if (teardown) destroy(plugin);
            else Handler.fire(30_000);
            pending.error(teardown ? "destroyed" : "timed out");
            assert stream.closed;
            Handler.next(); // Superseded worker result.
            call(plugin, "read", "id", id).error(teardown ? "destroyed" : "unknown");
            if (!teardown) {
                Stream fresh = new Stream();
                String retry = document(plugin, fresh, 3).getString("id");
                assert read(plugin, retry).value() instanceof JSONObject;
                destroy(plugin);
                assert fresh.closed;
            }
        } finally {
            stream.release.countDown();
            destroy(plugin);
        }
    }

    private static void contactLookup() throws Exception {
        Contacts plugin = new Contacts();
        Intent data = new Intent("test", new Uri());
        host.resolver.hold = true;
        Reply first = call(plugin, "pick");
        plugin.onActivityResult(host.code, -1, data);
        try {
            assert host.resolver.entered.await(2, TimeUnit.SECONDS);
            Handler.fire(25_000);
            first.error("timed out");
            assert host.resolver.token.isCanceled();
        } finally {
            host.resolver.release.countDown();
        }
        Reply next = call(plugin, "pick");
        Handler.next();
        next.pending();
        plugin.onActivityResult(host.code, -1, data);
        Handler.next();
        JSONObject contact = (JSONObject)next.value();
        assert contact.getString("name").equals("Sample") && contact.getString("phone").equals("123");
        host.resolver.nullPhone = true;
        Reply invalid = call(plugin, "pick");
        plugin.onActivityResult(host.code, -1, data);
        Handler.next();
        invalid.error("unavailable");
        assert host.resolver.closed == 3;
        destroy(plugin);
    }

    private static void storageErrors() throws Exception {
        SecureStorage plugin = new SecureStorage();
        for (Object key : new Object[] {"", 123, new String(new char[257])}) {
            call(plugin, "get", "key", key).await().error("Invalid");
        }
        call(plugin, "set", "key", "synthetic", "value", false).await().error("Invalid");
        call(plugin, "other", "key", "synthetic").await().error("Invalid");
        host.preferences.fail = true;
        Reply denied = call(plugin, "get", "key", "synthetic").await();
        denied.error("unavailable");
        assert !denied.result.toString().contains("Private");
        call(plugin, "delete", "key", "synthetic").await().error("unavailable");
        host.preferences.fail = false;
        host.preferences.stored = "unreadable";
        Reply corrupt = call(plugin, "get", "key", "synthetic").await();
        corrupt.error("unavailable");
        assert !corrupt.result.toString().contains("unreadable");
        assert host.preferences.stored.equals("unreadable");
        Handler.rejectTimers = true;
        call(plugin, "delete", "key", "synthetic").await().error("unavailable");
        assert host.preferences.commits == 1;
        Handler.rejectTimers = false;
        assert call(plugin, "delete", "key", "synthetic").await().value().equals(true);
        assert host.preferences.commits == 2;
        assert call(plugin, "get", "key", "synthetic").await().value() == JSONObject.NULL;
        destroy(plugin);
        call(plugin, "get", "key", "synthetic").await().error("closed");
    }

    private static void storageBlocked(boolean shutdown) throws Exception {
        SecureStorage plugin = new SecureStorage();
        host.preferences.block = true;
        Reply blocked = call(plugin, "delete", "key", "synthetic");
        try {
            assert host.preferences.entered.await(3, TimeUnit.SECONDS);
            blocked.pending();
            if (shutdown) {
                Reply queued = call(plugin, "delete", "key", "queued");
                queued.pending();
                destroy(plugin);
                blocked.error("closed");
                queued.error("closed");
            } else {
                Handler.fire(30_000);
                blocked.error("timed out");
            }
            Handler.idle();
        } finally {
            host.preferences.block = false;
            host.preferences.release.countDown();
        }
        // Wait behind the interrupted operation on the same serial executor.
        if (shutdown) plugin = new SecureStorage();
        assert call(plugin, "get", "key", "synthetic").await().value() == JSONObject.NULL;
        assert host.preferences.commits == 0 : "Late or queued delete reached preferences";
        assert call(plugin, "delete", "key", "synthetic").await().value().equals(true);
        assert host.preferences.commits == 1;
        destroy(plugin);
    }

    private static void storageQueueLimit() throws Exception {
        SecureStorage plugin = new SecureStorage();
        host.preferences.block = true;
        Reply running = call(plugin, "delete", "key", "running");
        try {
            assert host.preferences.entered.await(3, TimeUnit.SECONDS);
            Reply[] queue = new Reply[128];
            for (int i = 0; i < queue.length; ++i) {
                queue[i] = call(plugin, "delete", "key", "queued-" + i);
                queue[i].pending();
            }
            call(plugin, "delete", "key", "overflow").error("unavailable");
            destroy(plugin);
            running.error("closed");
            for (Reply queued : queue) queued.error("closed");
            Handler.idle();
            plugin = new SecureStorage();
            // All 128 slots must be reusable even while the provider is blocked.
            for (int i = 0; i < queue.length; ++i) {
                queue[i] = call(plugin, "get", "key", "next-" + i);
                queue[i].pending();
            }
            destroy(plugin);
            for (Reply queued : queue) queued.error("closed");
        } finally {
            host.preferences.block = false;
            host.preferences.release.countDown();
        }
        SecureStorage next = new SecureStorage();
        assert call(next, "get", "key", "running").await().value() == JSONObject.NULL;
        assert host.preferences.commits == 0;
        destroy(next);
    }

    private static void storageLateCommit() throws Exception {
        SecureStorage plugin = new SecureStorage();
        host.preferences.stored = "unreadable";
        host.preferences.blockCommit = true;
        Reply first = call(plugin, "delete", "key", "synthetic");
        Reply read;
        try {
            assert host.preferences.entered.await(3, TimeUnit.SECONDS);
            Handler.fire(30_000);
            first.error("timed out");
            destroy(plugin);
            plugin = new SecureStorage();
            read = call(plugin, "get", "key", "synthetic");
            read.pending();
            assert host.preferences.commits == 0;
        } finally {
            host.preferences.blockCommit = false;
            host.preferences.release.countDown();
        }
        assert read.await().value() == JSONObject.NULL;
        assert host.preferences.commits == 1;
        first.error("timed out");
        destroy(plugin);
    }

    public static void main(String[] args) {
        scenario("Biometric availability and lockout", AndroidCallbacks::biometricAvailability);
        scenario("Biometric provider failures and malformed input", AndroidCallbacks::biometricErrors);
        scenario("Biometric cancellation", AndroidCallbacks::biometricCancellation);
        scenario("Biometric pending, timeout, late callbacks and retry", AndroidCallbacks::biometricRetry);
        scenario("Biometric host stop and retry", () -> biometricLifecycle(false));
        scenario("Biometric host teardown", () -> biometricLifecycle(true));
        scenario("Storage input, provider failure and retry", AndroidCallbacks::storageErrors);
        scenario("Storage timeout before commit and retry", () -> storageBlocked(false));
        scenario("Storage host teardown cancels queued writes", () -> storageBlocked(true));
        scenario("Storage bounded queue and immediate reuse after teardown", AndroidCallbacks::storageQueueLimit);
        scenario("Storage in-flight commit followed by an ordered read after timeout", AndroidCallbacks::storageLateCommit);
        scenario("NFC settings timeout, stale reply and teardown", () -> settings(new Nfc()));
        scenario("Location settings timeout, stale reply and teardown", () -> settings(new LocationPlugin()));
        scenario("Location result bounds, pause and teardown", AndroidCallbacks::position);
        scenario("Location permission", () -> permission(new LocationPlugin(), "current"));
        scenario("QR permission", () -> permission(new QrScanner(), "scan"));
        scenario("Notification permission", () -> permission(new NotificationsPlugin(), "show", "title", "Test", "body", ""));
        scenario("Permission request", () -> permission(new Permissions(), "request", "permission", CAMERA));
        scenario("BLE authorization", () -> permission(new Ble(), "authorize"));
        scenario("BLE enable", () -> settings(new Ble()));
        scenario("NFC protocol and privacy", AndroidCallbacks::ndef);
        scenario("NFC timeout during connection", () -> interruptedNfc(false));
        scenario("NFC cancellation during connection", () -> interruptedNfc(true));
        scenario("NFC payload types", () -> {
            radio.enabled = true;
            Nfc plugin = new Nfc();
            call(plugin, "inspect", "includeId", "true").error("includeId");
            call(plugin, "write", "text", 3).error("text");
            call(plugin, "write", "text", " ").error("text");
        });
        scenario("Speech provider timeout, late init and teardown", AndroidCallbacks::speech);
        scenario("Speech types", () -> {
            TextToSpeech plugin = new TextToSpeech();
            call(plugin, "speak", "text", 5, "rate", 1).error("Invalid");
            call(plugin, "speak", "text", "t", "rate", "1").error("Invalid");
            call(plugin, "speak", "text", "t", "rate", 1, "language", false).error("Invalid");
        });
        scenario("Camera temporary file", () -> {
            external(new CameraPlugin(), "capture", false, "fullResolution", true);
            assert new java.io.File("cache/nsh-output").list().length == 0;
        });
        scenario("Contacts picker", () -> external(new Contacts(), "pick", JSONObject.NULL));
        scenario("Contacts editor", () -> external(new Contacts(), "add", "unconfirmed",
            "name", "Someone", "phone", "123", "waitForResult", true));
        scenario("Calendar editor", () -> external(new Calendar(), "add", "unconfirmed",
            "title", "Test", "start", 10, "end", 15, "waitForResult", true));
        scenario("Document picker", () -> external(new Files(), "open", JSONObject.NULL, "mimeType", "*/*"));
        scenario("Contact lookup deadline, stale worker, unreadable phone and retry", AndroidCallbacks::contactLookup);
        scenario("Document early EOF, growth, unknown length and exact EOF", AndroidCallbacks::streamSize);
        scenario("Document stream replacement, blocked I/O deadline and retry", () -> interruptedFile(false));
        scenario("Document blocked I/O teardown and late delivery", () -> interruptedFile(true));
        System.out.printf("%d calls, %d completions, %d failed scenarios%n", started, completed, failed);
        if (failed != 0 || started != completed || started == 0) {
            // Old implementations may own a non-daemon worker after teardown.
            System.err.println("Incomplete cases");
            System.exit(1);
        }
    }
}
