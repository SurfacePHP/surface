package dev.surfacephp.plugins.paths;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.io.File;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class Paths implements SurfacePlugin {
    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject result;
        try {
            try {
                if (!"directories".equals(operation)) throw new IllegalArgumentException();
                File data = activity.getFilesDir();
                File cache = activity.getCacheDir();
                File temp = new File(cache, "surface-tmp");
                if (!temp.isDirectory() && !temp.mkdir() && !temp.isDirectory()) throw new IllegalStateException();
                JSONObject value = new JSONObject().put("data", data.getAbsolutePath())
                    .put("cache", cache.getAbsolutePath()).put("temporary", temp.getAbsolutePath());
                result = new JSONObject().put("ok", true).put("value", value);
            } catch (RuntimeException error) {
                result = new JSONObject().put("ok", false).put("error", "Application directories unavailable");
            }
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
        complete.accept(result);
    }
}
