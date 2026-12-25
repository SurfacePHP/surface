package dev.surfacephp.plugins.clipboard;

import android.app.Activity;
import android.content.ClipData;
import android.content.ClipboardManager;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class Clipboard implements SurfacePlugin {
    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject response = new JSONObject();
        try {
            if (!activity.hasWindowFocus()) {
                throw new IllegalStateException("Clipboard requires a focused application window");
            }
            ClipboardManager clipboard = activity.getSystemService(ClipboardManager.class);
            if (clipboard == null) {
                throw new IllegalStateException("Clipboard service unavailable");
            }
            Object value;
            switch (operation) {
                case "readText":
                    ClipData clip = clipboard.getPrimaryClip();
                    CharSequence text = clip == null || clip.getItemCount() == 0
                        ? null : clip.getItemAt(0).getText();
                    value = text == null ? JSONObject.NULL : text.toString();
                    break;
                case "writeText":
                    if (!(payload.opt("text") instanceof String)) {
                        throw new IllegalArgumentException("text must be a string");
                    }
                    clipboard.setPrimaryClip(ClipData.newPlainText("", payload.getString("text")));
                    value = true;
                    break;
                default:
                    throw new IllegalArgumentException("Unknown clipboard operation");
            }
            response.put("ok", true).put("value", value);
        } catch (RuntimeException | JSONException error) {
            response = failure(error);
        }
        complete.accept(response);
    }

    private JSONObject failure(Exception error) {
        try {
            return new JSONObject().put("ok", false).put("error",
                error.getMessage() == null ? error.getClass().getSimpleName() : error.getMessage());
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }
}
