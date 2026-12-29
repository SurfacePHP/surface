package dev.surfacephp.plugins.review;

import android.app.Activity;
import android.content.Intent;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import com.google.android.play.core.review.ReviewManager;
import com.google.android.play.core.review.ReviewManagerFactory;
import dev.surfacephp.app.SurfacePlugin;
import java.util.Map;
import java.util.function.Consumer;
import org.json.JSONObject;

public final class Review implements SurfacePlugin {
    private final Handler main = new Handler(Looper.getMainLooper());
    private Consumer<JSONObject> pending;
    private final Runnable timeout = () -> finish(error("timeout"));

    private static JSONObject ok(Object value) {
        return new JSONObject(Map.of("ok", true, "value", value));
    }

    private static JSONObject error(String reason) {
        return new JSONObject(Map.of("ok", false, "error", reason));
    }

    private void finish(JSONObject result) {
        Consumer<JSONObject> callback = pending;
        if (callback == null) return;
        pending = null;
        main.removeCallbacks(timeout);
        callback.accept(result);
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        if ("backend".equals(op)) { done.accept(ok("google-play")); return; }
        if (pending != null) { done.accept(error("busy")); return; }
        if ("store".equals(op)) {
            Uri url = Uri.parse("https://play.google.com/store/apps/details?id=" + Uri.encode(activity.getPackageName()));
            try {
                activity.startActivity(new Intent(Intent.ACTION_VIEW, url));
                done.accept(ok(true));
            } catch (RuntimeException failure) {
                done.accept(error("unavailable"));
            }
            return;
        }
        if (!"request".equals(op)) { done.accept(error("invalid")); return; }
        pending = done;
        main.postDelayed(timeout, 120000);
        try {
            ReviewManager manager = ReviewManagerFactory.create(activity);
            manager.requestReviewFlow().addOnCompleteListener(task -> {
                if (pending != done) return;
                if (!task.isSuccessful() || activity.isFinishing() || activity.isDestroyed() || !activity.hasWindowFocus()) {
                    finish(error("unavailable")); return;
                }
                try {
                    manager.launchReviewFlow(activity, task.getResult()).addOnCompleteListener(flow -> {
                        if (pending == done) finish(flow.isSuccessful() ? ok("requested") : error("unavailable"));
                    });
                } catch (RuntimeException failure) {
                    finish(error("unavailable"));
                }
            });
        } catch (RuntimeException failure) {
            finish(error("unavailable"));
        }
    }

    @Override public void onHostDestroyed() { finish(error("cancelled")); }
}
