package dev.surfacephp.app;

import android.app.Activity;
import android.content.Intent;
import java.util.function.Consumer;
import org.json.JSONObject;

/**
 * An optional, packaged Android plugin with a public no-argument constructor.
 * Calls run on the Activity's UI thread. Complete once, from any thread, with
 * {"ok":true,"value":...} or {"ok":false,"error":"..."}.
 * The host reserves the "poll" operation for collecting completed calls.
 */
public interface SurfacePlugin {
    /** The host combines protection requested by plugins and SystemWindow. */
    interface WindowProtection {
        void setPluginProtection(SurfacePlugin owner, boolean enabled);
    }

    void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete);

    /** Ignore request codes not belonging to this plugin. */
    default void onActivityResult(int requestCode, int resultCode, Intent data) {}

    /** Ignore request codes not belonging to this plugin. */
    default void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {}

    /** Release transient resources when the application leaves the foreground. */
    default void onHostStopped() {}

    /** Release listeners, pending intents and workers before the Activity is discarded. */
    default void onHostDestroyed() {}
}
