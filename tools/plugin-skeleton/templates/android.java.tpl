package dev.@JAVA_VENDOR@.plugins.@PLUGIN@;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class @CLASS@ implements SurfacePlugin {
    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject response = new JSONObject();
        boolean ping = "ping".equals(operation);
        try {
            response.put("ok", ping);
            response.put(ping ? "value" : "error", ping ? "pong" : "Unknown @PLUGIN@ operation");
        } catch (JSONException error) {
            throw new IllegalStateException(error);
        }
        complete.accept(response);
    }
}
