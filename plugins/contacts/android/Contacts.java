package dev.surfacephp.plugins.contacts;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.content.Intent;
import android.provider.ContactsContract;
import android.provider.ContactsContract.CommonDataKinds.Phone;
import android.database.Cursor;
import android.content.ContentResolver;
import android.net.Uri;
import android.os.CancellationSignal;
import android.os.Handler;
import android.os.Looper;

public final class Contacts implements SurfacePlugin {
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
            if ("pick".equals(op)) {
                if (pending != null) throw new IllegalStateException("Picker already open");
                pickCode = 0x7b00 | (++serial & 0xff);
                resolver = a.getContentResolver();
                pending = done;
                ui.postDelayed(pickTimeout, 240_000);
                a.startActivityForResult(new Intent(Intent.ACTION_PICK, Phone.CONTENT_URI), pickCode);
            } else if ("add".equals(op)) {
                if (!(p.opt("name") instanceof String) || p.getString("name").trim().isEmpty()
                        || !(p.opt("phone") instanceof String) || p.getString("phone").trim().isEmpty()
                        || (p.has("waitForResult") && !(p.opt("waitForResult") instanceof Boolean)))
                    throw new IllegalArgumentException("Invalid contact arguments");
                Intent intent = new Intent(Intent.ACTION_INSERT, ContactsContract.RawContacts.CONTENT_URI)
                    .putExtra(ContactsContract.Intents.Insert.NAME, p.getString("name"))
                    .putExtra(ContactsContract.Intents.Insert.PHONE, p.getString("phone"))
                    .putExtra(ContactsContract.Intents.Insert.EMAIL, p.optString("email"));
                if (p.optBoolean("waitForResult")) {
                    if (editor != null) throw new IllegalStateException("Contact editor already open");
                    intent.putExtra("finishActivityOnSaveCompleted", true);
                    editorCode = 0x7c00 | (++serial & 0xff);
                    editor = done;
                    ui.postDelayed(editorTimeout, 240_000);
                    a.startActivityForResult(intent, editorCode);
                } else {
                    a.startActivity(intent);
                    reply(done, true, null);
                }
            } else throw new IllegalArgumentException("Unknown operation");
        } catch (Exception error) {
            if (pending == done) finishPick(null, "Cannot open contact picker");
            else if (editor == done) finishEditor(null, "Cannot open contact editor");
            else reply(done, null, error.toString());
        }
    }
    private static int serial;
    private int pickCode, editorCode;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable editorTimeout = () -> finishEditor(null, "Contact editor timed out; save unconfirmed");
    private final Runnable pickTimeout = () -> finishPick(null, "Contact picker timed out");
    private Consumer<JSONObject> editor;
    private ContentResolver resolver;
    private Consumer<JSONObject> pending;
    private CancellationSignal lookup;

    private void finishEditor(String result, String error) {
        if (editor == null) return;
        ui.removeCallbacks(editorTimeout);
        Consumer<JSONObject> callback = editor;
        editor = null;
        reply(callback, result, error);
    }

    private void finishPick(JSONObject value, String error) {
        if (pending == null) return;
        ui.removeCallbacks(pickTimeout);
        Consumer<JSONObject> done = pending;
        pending = null;
        resolver = null;
        if (lookup != null) {
            try { lookup.cancel(); } catch (RuntimeException ignored) {}
            lookup = null;
        }
        reply(done, value, error);
    }

    @Override public void onHostDestroyed() {
        finishEditor(null, "Contact host destroyed");
        finishPick(null, "Contact host destroyed");
    }

    @Override
    public void onActivityResult(int code, int result, Intent data) {
        if (code == editorCode && editor != null) {
            finishEditor(result == Activity.RESULT_OK ? "saved" : "unconfirmed", null);
            return;
        }
        if (code != pickCode || pending == null || lookup != null) return;
        if (result != Activity.RESULT_OK) {
            finishPick(null, null);
            return;
        }
        Uri uri = data == null ? null : data.getData();
        if (uri == null || !ContactsContract.AUTHORITY.equals(uri.getAuthority()) || !"content".equals(uri.getScheme())) {
            finishPick(null, "Invalid contact URI");
            return;
        }
        ContentResolver source = resolver;
        CancellationSignal signal = lookup = new CancellationSignal();
        ui.removeCallbacks(pickTimeout);
        ui.postDelayed(pickTimeout, 25_000);
        new Thread(() -> {
            JSONObject value;
            try (Cursor c = source.query(uri, new String[]{Phone.DISPLAY_NAME, Phone.NUMBER}, null, null, null, signal)) {
                if (c == null || !c.moveToFirst() || c.isNull(1)) throw new IllegalStateException();
                value = new JSONObject().put("name", c.isNull(0) ? "" : c.getString(0)).put("phone", c.getString(1));
            } catch (Exception e) {
                ui.post(() -> { if (lookup == signal) finishPick(null, "Contact unavailable"); });
                return;
            }
            ui.post(() -> { if (lookup == signal) finishPick(value, null); });
        }, "Surface contacts").start();
    }
}
