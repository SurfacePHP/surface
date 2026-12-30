package dev.surfacephp.foldcontrol;

import android.app.Activity;
import android.os.Bundle;
import android.os.SystemClock;
import android.util.Log;
import android.widget.TextView;
import java.util.function.Consumer;

// Independent Android 35 experiment. No SurfacePHP, native libraries or plugins.
// The uninstrumented control does not read Settings or install other listeners.
public final class Control extends Activity {
    private static final String PREFIX = "androidx.window.extensions.";
    private TextView label;
    private Object component;
    private SettingsTrace trace;
    private String layout;
    private final Consumer<Object> callback = info -> {
        Log.i("FoldControl", "layout " + SystemClock.uptimeMillis() + " " + info);
        runOnUiThread(() -> {
            layout = String.valueOf(info);
            label.setText(layout);
        });
    };

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        label = new TextView(this);
        setContentView(label);
        try {
            Object provider = Class.forName(PREFIX + "WindowExtensionsProvider")
                .getMethod("getWindowExtensions").invoke(null);
            component = Class.forName(PREFIX + "WindowExtensions")
                .getMethod("getWindowLayoutComponent").invoke(provider);
            Class.forName(PREFIX + "layout.WindowLayoutComponent")
                .getMethod("addWindowLayoutInfoListener", Activity.class, Consumer.class)
                .invoke(component, this, callback);
            if (getIntent().getBooleanExtra("trace", false)) {
                trace = new SettingsTrace(getContentResolver(), () -> layout);
            }
            Log.i("FoldControl", "registered");
        } catch (ReflectiveOperationException e) {
            throw new IllegalStateException(e);
        }
    }

    @Override protected void onDestroy() {
        try {
            if (trace != null) trace.close();
            Class.forName(PREFIX + "layout.WindowLayoutComponent")
                .getMethod("removeWindowLayoutInfoListener", Consumer.class).invoke(component, callback);
        } catch (ReflectiveOperationException e) {
            throw new IllegalStateException(e);
        } finally {
            super.onDestroy();
        }
    }
}
