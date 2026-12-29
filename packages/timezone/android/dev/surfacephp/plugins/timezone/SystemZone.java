package dev.surfacephp.plugins.timezone;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.TimeZone;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class SystemZone implements SurfacePlugin {
    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject result;
        try {
            Object raw = payload.opt("timestamp");
            if (!"current".equals(operation) || !(raw instanceof Long || raw instanceof Integer)
                    || ((Number) raw).longValue() < -62135596800L || ((Number) raw).longValue() > 253402300799L) {
                result = new JSONObject().put("ok", false).put("error", "Expected current with Unix seconds");
            } else {
                TimeZone zone = TimeZone.getDefault();
                long millis = ((Number) raw).longValue() * 1000L;
                JSONObject value = new JSONObject().put("id", zone.getID())
                    .put("offsetSeconds", zone.getOffset(millis) / 1000);
                result = new JSONObject().put("ok", true).put("value", value);
            }
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
        complete.accept(result);
    }
}
