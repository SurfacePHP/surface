package dev.surfacephp.fixture;

import android.app.Activity;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.util.Log;
import android.view.View;
import dev.surfacephp.app.SurfacePlugin;
import java.io.File;
import java.io.FileInputStream;
import java.lang.reflect.Field;
import java.util.function.Consumer;
import org.json.JSONObject;

/** Read the test Activity's actual last callback without installing a second listener. */
public final class FoldProbe implements SurfacePlugin {
    private final Handler main = new Handler(Looper.getMainLooper());
    private String last;
    private int samples;

    private static Object read(Object instance, String name) throws Exception {
        Field field = instance.getClass().getDeclaredField(name);
        field.setAccessible(true);
        return field.get(instance);
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        try {
            Object folds = read(activity, "folds");
            // Avoid warming the Settings cache or repeatedly waking the UI thread
            // during launch and the first transition. A missing pane times out
            // after 25 seconds; sample the stalled state before any recovery input.
            main.postDelayed(() -> observe(activity, folds), 12000);
            done.accept(new JSONObject().put("ok", true).put("value", true));
        } catch (Exception error) {
            throw new IllegalStateException(error);
        }
    }

    private void observe(Activity activity, Object folds) {
        try {
            Object current = read(folds, "current");
            View view = (View) read(folds, "view");
            String feature = Settings.Global.getString(activity.getContentResolver(), "display_features");
            File file = new File(activity.getFilesDir(), "fold-count");
            int count = -1;
            if (file.isFile()) {
                try (FileInputStream stream = new FileInputStream(file)) {
                    count = stream.read() - '0';
                }
            }
            String value = "global=" + feature + " component=" + (read(folds, "component") != null)
                + " view=" + view.getWidth() + "x" + view.getHeight() + " php=" + count + " callback=" + current;
            if (!value.equals(last) || samples % 25 == 0) Log.i("SurfacePHP", "FoldTrace " + samples + " " + value);
            last = value;
            if (++samples < 600) main.postDelayed(() -> observe(activity, folds), 200);
        } catch (Exception error) {
            Log.e("SurfacePHP", "FoldTrace error", error);
        }
    }

    @Override public void onHostDestroyed() {
        main.removeCallbacksAndMessages(null);
    }
}
