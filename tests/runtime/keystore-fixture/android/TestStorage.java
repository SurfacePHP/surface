package dev.surfacephp.fixture;

import android.app.Activity;
import android.content.Context;
import android.os.Build;
import dev.surfacephp.app.SurfacePlugin;
import java.security.KeyStore;
import java.util.Map;
import java.util.function.Consumer;
import org.json.JSONObject;

/** Simulate loss of the disposable application's own Keystore entry. */
public final class TestStorage implements SurfacePlugin {
    private Map<String, ?> snapshot;

    @Override public void call(Activity activity, String operation, JSONObject args, Consumer<JSONObject> done) {
        if (!"dev.surfacephp.teststorage".equals(activity.getPackageName())
                || !Build.MODEL.contains("sdk_gphone") || !Build.HARDWARE.startsWith("ranchu")) {
            throw new IllegalStateException("Test emulator required");
        }
        String alias = "dev.surfacephp.secure_storage.v1";
        try {
            KeyStore store = KeyStore.getInstance("AndroidKeyStore");
            store.load(null);
            Map<String, ?> entries = activity.getSharedPreferences("surface_secure_storage", Context.MODE_PRIVATE).getAll();
            boolean ok;
            if ("reset".equals(operation) && snapshot == null && entries.size() == 1 && store.containsAlias(alias)) {
                snapshot = entries;
                store.deleteEntry(alias);
                ok = !store.containsAlias(alias);
            } else {
                ok = "retained".equals(operation) && entries.equals(snapshot) && !store.containsAlias(alias);
            }
            done.accept(new JSONObject().put("ok", true).put("value", ok));
        } catch (Exception failure) {
            throw new IllegalStateException("Keystore fixture unavailable");
        }
    }
}
