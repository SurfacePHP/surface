package dev.surfacephp.foldcontrol;

import android.content.ContentResolver;
import android.database.ContentObserver;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.provider.Settings;
import android.util.Log;
import java.util.function.Supplier;

/** Optional emulator diagnostic. Register after the system Window Extensions observer. */
final class SettingsTrace extends ContentObserver implements AutoCloseable {
    private static final String KEY = "display_features";
    private final Handler main = new Handler(Looper.getMainLooper());
    private final ContentResolver resolver;
    private final Supplier<String> layout;
    private int changes;

    SettingsTrace(ContentResolver resolver, Supplier<String> layout) {
        super(new Handler(Looper.getMainLooper()));
        this.resolver = resolver;
        this.layout = layout;
        resolver.registerContentObserver(Settings.Global.getUriFor(KEY), false, this);
    }

    private static String name(String setting) {
        if (setting == null) return "absent";
        if (setting.isEmpty()) return "empty";
        if ("hinge-[530,0,550,2400]-flat".equals(setting)) return "hinge";
        if ("fold-[540,0,540,2400]-flat".equals(setting)) return "flat";
        return "other";
    }

    private String window() {
        String info = layout.get();
        if (info == null) return "pending";
        if (info.contains("ExtensionDisplayFeatures[  ]")) return "none";
        if (info.contains("Rect(530, 0 - 550, 2400), type=HINGE, state=FLAT")) return "hinge";
        if (info.contains("Rect(540, 0 - 540, 2400), type=FOLD, state=FLAT")) return "flat";
        return "other";
    }

    @Override public void onChange(boolean self, Uri uri) {
        String first = name(Settings.Global.getString(resolver, KEY));
        final int number = ++changes;
        final long start = SystemClock.uptimeMillis();
        String previous = window();
        main.postDelayed(() -> {
            String later = name(Settings.Global.getString(resolver, KEY));
            Log.i("FoldControl", "sample=" + number + " initial=" + first + " later=" + later
                    + " previous=" + previous + " window=" + window()
                    + " elapsed=" + (SystemClock.uptimeMillis() - start));
        }, 350);
    }

    @Override public void close() {
        resolver.unregisterContentObserver(this);
        main.removeCallbacksAndMessages(null);
    }
}
