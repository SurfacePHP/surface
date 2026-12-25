package dev.surfacephp.plugins.screenshots;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.view.Window;
import android.view.WindowManager;
import android.view.PixelCopy;
import android.graphics.Bitmap;
import android.os.Handler;
import android.os.Build;
import java.util.ArrayDeque;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;

public final class Screenshots implements SurfacePlugin {
    private final ArrayDeque<Boolean> changes = new ArrayDeque<>();
    private WindowManager manager;
    private Consumer<Integer> observer;
    private boolean visible;
    private int captureGeneration;

    private void observe(Activity activity) {
        if (Build.VERSION.SDK_INT < 35) throw new IllegalStateException("Screen recording detection requires Android 15");
        if (observer != null) return;
        WindowManager wm = activity.getWindowManager();
        Consumer<Integer> callback = new Consumer<Integer>() {
            @Override public void accept(Integer state) {
                if (observer != this) return;
                boolean value = state == WindowManager.SCREEN_RECORDING_STATE_VISIBLE;
                if (visible == value) return;
                visible = value;
                if (changes.size() == 32) changes.removeFirst();
                changes.addLast(value);
            }
        };
        int initial = wm.addScreenRecordingCallback(activity.getMainExecutor(), callback);
        manager = wm;
        observer = callback;
        visible = initial == WindowManager.SCREEN_RECORDING_STATE_VISIBLE;
    }

    private void stopObserving() {
        if (observer == null) return;
        if (Build.VERSION.SDK_INT >= 35) manager.removeScreenRecordingCallback(observer);
        manager = null;
        observer = null;
        changes.clear();
    }

    @Override public void onHostStopped() {
        captureGeneration++;
    }

    @Override public void onHostDestroyed() {
        captureGeneration++;
        stopObserving();
    }

    private static void reply(Consumer<JSONObject> done, Object value, String error) {
        try {
            JSONObject response = new JSONObject().put("ok", error == null);
            if (error != null) response.put("error", error);
            else response.put("value", value == null ? JSONObject.NULL : value);
            done.accept(response);
        } catch (JSONException invalid) {
            throw new IllegalStateException(invalid);
        }
    }

    @Override
    public void call(Activity a, String op, JSONObject p, Consumer<JSONObject> done) {
        try {
            Window window = a.getWindow();
            int flag = WindowManager.LayoutParams.FLAG_SECURE;
            boolean secure = (window.getAttributes().flags & flag) != 0;
            if ("watchRecording".equals(op)) {
                observe(a);
                reply(done, visible, null);
            } else if ("nextRecordingChange".equals(op)) {
                if (observer == null) throw new IllegalStateException("Start monitoring with watchRecording first");
                reply(done, changes.pollFirst(), null);
            } else if ("stopWatching".equals(op)) {
                stopObserving();
                reply(done, true, null);
            } else if ("protect".equals(op)) {
                if (!(a instanceof SurfacePlugin.WindowProtection)) throw new IllegalStateException("Update the Android host");
                if (!(p.opt("enabled") instanceof Boolean)) throw new IllegalArgumentException("Expected a boolean");
                ((SurfacePlugin.WindowProtection) a).setPluginProtection(this, p.getBoolean("enabled"));
                if (p.getBoolean("enabled")) captureGeneration++;
                reply(done, true, null);
            } else if ("isProtected".equals(op)) {
                reply(done, secure, null);
            } else if ("capture".equals(op)) {
                if (secure) throw new IllegalStateException("Window is protected");
                int w = window.getDecorView().getWidth(), h = window.getDecorView().getHeight();
                if (w <= 0 || h <= 0 || (long) w * h > 16000000 || capturing)
                    throw new IllegalStateException("Capture unavailable");
                Bitmap image = Bitmap.createBitmap(w, h, Bitmap.Config.ARGB_8888);
                int generation = captureGeneration;
                Handler main = new Handler(a.getMainLooper());
                PixelCopy.request(window, image, status -> {
                    if (status != PixelCopy.SUCCESS || generation != captureGeneration
                            || (window.getAttributes().flags & flag) != 0) {
                        image.recycle();
                        capturing = false;
                        reply(done, null, status == PixelCopy.SUCCESS ? "Window capture cancelled" : "Window capture failed: " + status);
                        return;
                    }
                    new Thread(() -> {
                        File file = null;
                        try {
                            file = File.createTempFile("capture-", ".png", a.getCacheDir());
                            try (FileOutputStream stream = new FileOutputStream(file)) {
                                if (!image.compress(Bitmap.CompressFormat.PNG, 100, stream)) throw new IOException("PNG failed");
                            }
                            File output = file;
                            if (!main.post(() -> {
                                capturing = false;
                                if (generation != captureGeneration || (window.getAttributes().flags & flag) != 0) {
                                    output.delete();
                                    reply(done, null, "Window capture cancelled");
                                    return;
                                }
                                reply(done, output.getAbsolutePath(), null);
                            })) {
                                throw new IOException("Application closed");
                            }
                        } catch (Exception e) {
                            if (file != null) file.delete();
                            capturing = false;
                            reply(done, null, e.toString());
                        } finally {
                            image.recycle();
                        }
                    }).start();
                }, main);
                capturing = true;
            } else throw new IllegalArgumentException("Unknown operation");
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }
    private volatile boolean capturing;
}
