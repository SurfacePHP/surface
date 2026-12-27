package dev.surfacephp.plugins.battery;

import android.app.Activity;
import android.content.Intent;
import android.content.IntentFilter;
import android.os.BatteryManager;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class Battery implements SurfacePlugin {
    private static JSONObject failure(String error) throws JSONException {
        return new JSONObject().put("ok", false).put("error", error);
    }

    private static JSONObject status(Activity activity) throws JSONException {
        Intent data = activity.registerReceiver(null, new IntentFilter(Intent.ACTION_BATTERY_CHANGED));
        if (data == null || !data.getBooleanExtra(BatteryManager.EXTRA_PRESENT, true)) {
            return failure("System battery unavailable");
        }
        int level = data.getIntExtra(BatteryManager.EXTRA_LEVEL, -1);
        int scale = data.getIntExtra(BatteryManager.EXTRA_SCALE, -1);
        if (level < 0 || scale <= 0 || level > scale) return failure("Battery level unavailable");
        int state = data.getIntExtra(BatteryManager.EXTRA_STATUS, BatteryManager.BATTERY_STATUS_UNKNOWN);
        Object charging = state == BatteryManager.BATTERY_STATUS_UNKNOWN
            ? JSONObject.NULL : state == BatteryManager.BATTERY_STATUS_CHARGING;
        JSONObject value = new JSONObject().put("percent", Math.round(100.0 * level / scale)).put("charging", charging);
        return new JSONObject().put("ok", true).put("value", value);
    }

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject result;
        try {
            try {
                result = "status".equals(operation) ? status(activity) : failure("Unknown battery operation");
            } catch (RuntimeException error) {
                result = failure("Cannot read battery");
            }
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
        complete.accept(result);
    }
}
