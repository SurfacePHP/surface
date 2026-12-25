package dev.surfacephp.plugins.nfc;

import android.app.Activity;
import android.content.Intent;
import android.provider.Settings;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import org.json.JSONArray;
import android.nfc.NfcAdapter;
import android.nfc.NdefMessage;
import android.nfc.NdefRecord;
import android.nfc.tech.Ndef;
import android.os.Handler;
import android.os.Looper;
import java.util.Arrays;
import java.util.concurrent.atomic.AtomicReference;
import java.nio.charset.StandardCharsets;

public final class Nfc implements SurfacePlugin {
    private static int serial;
    private int settingsCode;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable settingsTimeout = () -> finishSettings(false, "NFC settings timed out");
    private Consumer<JSONObject> enabling;
    private NfcAdapter requested;
    private Reader reader;

    @Override public void onActivityResult(int code, int result, Intent data) {
        if (code != settingsCode || enabling == null) return;
        try {
            finishSettings(requested.isEnabled(), null);
        } catch (RuntimeException unavailable) {
            finishSettings(false, "NFC settings unavailable");
        }
    }

    private void finishSettings(boolean enabled, String error) {
        if (enabling == null) return;
        Consumer<JSONObject> done = enabling;
        ui.removeCallbacks(settingsTimeout);
        enabling = null;
        requested = null;
        reply(done, enabled, error);
    }

    private static void reply(Consumer<JSONObject> done, Object value, String error) {
        try {
            JSONObject response = new JSONObject().put("ok", error == null);
            if (error != null) response.put("error", error);
            else response.put("value", value == null ? JSONObject.NULL : value);
            done.accept(response);
        } catch (JSONException invalid) {
            throw new IllegalStateException(invalid);
        }
    }

    @Override
    public void call(Activity a, String op, JSONObject p, Consumer<JSONObject> done) {
        try {
            if ("cancel".equals(op)) {
                onHostStopped();
                reply(done, true, null);
                return;
            }
            NfcAdapter adapter = NfcAdapter.getDefaultAdapter(a);
            if ("requestEnable".equals(op)) {
                if (enabling != null || reader != null) throw new IllegalStateException("NFC busy");
                if (adapter == null || adapter.isEnabled()) {
                    reply(done, adapter != null, null);
                    return;
                }
                settingsCode = 0x7800 | (++serial & 0xff);
                requested = adapter;
                enabling = done;
                ui.postDelayed(settingsTimeout, 120_000);
                try {
                    a.startActivityForResult(new Intent(Settings.Panel.ACTION_NFC), settingsCode);
                } catch (android.content.ActivityNotFoundException missingPanel) {
                    a.startActivityForResult(new Intent(Settings.ACTION_NFC_SETTINGS), settingsCode);
                }
                return;
            }
            if ("available".equals(op)) {
                reply(done, adapter != null && adapter.isEnabled(), null);
                return;
            }
            boolean inspect = "inspect".equals(op);
            if (inspect && p.has("includeId") && !(p.opt("includeId") instanceof Boolean))
                throw new IllegalArgumentException("includeId must be a boolean");
            boolean includeId = inspect && p.optBoolean("includeId", false);
            if (!inspect && !"read".equals(op) && !"write".equals(op)) throw new IllegalArgumentException("Unknown operation");
            if ("write".equals(op) && (!(p.opt("text") instanceof String) || p.getString("text").trim().isEmpty()
                    || p.getString("text").getBytes(StandardCharsets.UTF_8).length > 32_000))
                throw new IllegalArgumentException("Invalid NFC text");
            if (adapter == null || !adapter.isEnabled()) throw new IllegalStateException("NFC disabled or missing");
            if (enabling != null || reader != null) throw new IllegalStateException("NFC busy");
            Reader session = new Reader(a, adapter, done, "write".equals(op) ? p.getString("text") : null,
                inspect, includeId);
            reader = session;
            session.start();
        } catch (Exception error) {
            if (enabling == done) finishSettings(false, "NFC settings unavailable");
            else if (reader != null && reader.done == done) reader.finish(null, "NFC reader unavailable");
            else reply(done, null, error.toString());
        }
    }

    private final class Reader {
        final Activity owner;
        final NfcAdapter adapter;
        final Consumer<JSONObject> done;
        final String text;
        final boolean inspect, includeId;
        final AtomicReference<Ndef> active = new AtomicReference<>();
        boolean busy;
        volatile boolean cancelled;
        final Runnable timeout = () -> finish(null, busy ? "NFC transfer timed out" : "No tag detected within 30 seconds");

        Reader(Activity owner, NfcAdapter adapter, Consumer<JSONObject> done, String text,
               boolean inspect, boolean includeId) {
            this.owner = owner;
            this.adapter = adapter;
            this.done = done;
            this.text = text;
            this.inspect = inspect;
            this.includeId = includeId;
        }

        void start() {
            ui.postDelayed(timeout, 30_000);
            adapter.enableReaderMode(owner, tag -> ui.post(() -> {
                if (reader != this || busy) return;
                busy = true;
                new Thread(() -> handle(tag), "Surface NFC").start();
            }), NfcAdapter.FLAG_READER_NFC_A | NfcAdapter.FLAG_READER_NFC_B | NfcAdapter.FLAG_READER_NFC_F
                | NfcAdapter.FLAG_READER_NFC_V, null);
        }

        void handle(android.nfc.Tag tag) {
            try {
                Object result;
                try {
                    result = transfer(Ndef.get(tag));
                } finally {
                    closeConnection();
                }
                if (inspect) {
                    JSONArray technologies = new JSONArray();
                    for (String tech : tag.getTechList()) {
                        technologies.put(tech.substring(tech.lastIndexOf('.') + 1));
                    }
                    JSONObject info = (JSONObject) result;
                    info.put("technologies", technologies);
                    if (includeId) {
                        StringBuilder uid = new StringBuilder();
                        for (byte b : tag.getId()) uid.append(String.format("%02X", b & 255));
                        info.put("uid", uid.toString());
                    }
                }
                ui.post(() -> finish(result, null));
            } catch (android.nfc.TagLostException lost) {
                ui.post(() -> finish(null, "Tag lost; hold it closer and retry"));
            } catch (Exception e) {
                ui.post(() -> finish(null, e.toString()));
            }
        }

        Object transfer(Ndef connection) throws Exception {
            if (connection == null) {
                if (inspect) return summary("non-ndef", 0, 0);
                throw new IllegalArgumentException("Tag detected without NDEF support");
            }
            active.set(connection);
            if (cancelled) throw new InterruptedException();
            if (text != null) {
                NdefMessage message = encode(text, connection.isWritable(), connection.getMaxSize());
                connection.connect();
                if (cancelled) throw new InterruptedException();
                connection.writeNdefMessage(message);
                return true;
            }
            // Reader mode already read NDEF during discovery. Avoid a second radio round trip.
            NdefMessage message = connection.getCachedNdefMessage();
            if (message == null) {
                connection.connect();
                if (cancelled) throw new InterruptedException();
                message = connection.getNdefMessage();
            }
            return decode(message, inspect);
        }

        // Closing an NDEF connection from another thread cancels outstanding radio I/O.
        void closeConnection() {
            Ndef open = active.getAndSet(null);
            if (open != null) {
                try { open.close(); } catch (Exception ignored) {}
            }
        }

        void finish(Object result, String error) {
            if (reader != this) return;
            reader = null;
            cancelled = true;
            ui.removeCallbacks(timeout);
            closeConnection();
            try { adapter.disableReaderMode(owner); } catch (RuntimeException ignored) {}
            reply(done, result, error);
        }
    }

    static NdefMessage encode(String text, boolean writable, int capacity) {
        NdefMessage message = new NdefMessage(NdefRecord.createTextRecord("en", text));
        if (!writable || message.getByteArrayLength() > capacity)
            throw new IllegalArgumentException("Tag locked or too small");
        return message;
    }

    static Object decode(NdefMessage message, boolean inspect) throws JSONException {
        NdefRecord[] records = message == null ? new NdefRecord[0] : message.getRecords();
        String kind = records.length == 0 ? "empty" : "other";
        for (NdefRecord r : records) {
            if (r.toUri() != null) kind = "uri";
            if (r.getTnf() != NdefRecord.TNF_WELL_KNOWN || !Arrays.equals(r.getType(), NdefRecord.RTD_TEXT)) continue;
            byte[] bytes = r.getPayload();
            if (bytes.length == 0) continue;
            int offset = 1 + (bytes[0] & 63);
            if (offset > bytes.length) continue;
            if (inspect) return summary("text", records.length, bytes.length - offset);
            return new String(bytes, offset, bytes.length - offset,
                (bytes[0] & 128) == 0 ? StandardCharsets.UTF_8 : StandardCharsets.UTF_16);
        }
        if (inspect) return summary(kind, records.length, 0);
        throw new IllegalArgumentException("No NDEF text record (" + kind + ")");
    }

    private static JSONObject summary(String kind, int count, int size) throws JSONException {
        return new JSONObject().put("kind", kind).put("records", count).put("textBytes", size);
    }

    @Override
    public void onHostStopped() {
        if (reader != null) reader.finish(null, "NFC cancelled");
    }

    @Override public void onHostDestroyed() {
        finishSettings(false, "NFC host destroyed");
        onHostStopped();
    }
}
