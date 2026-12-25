package dev.surfacephp.app;

import android.os.Bundle;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.res.Configuration;
import android.system.ErrnoException;
import android.system.Os;
import android.util.Log;
import android.app.Activity;
import com.longbridge.nsh.NshView;
import com.longbridge.nsh.SurfaceBridge;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.nio.file.Files;
import java.nio.charset.StandardCharsets;
import java.io.ByteArrayOutputStream;
import java.io.FileNotFoundException;
import java.util.HashMap;
import java.util.Iterator;
import java.util.Map;
import java.util.UUID;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import org.json.JSONObject;
import org.json.JSONArray;
import org.json.JSONTokener;
import org.json.JSONException;

public final class SurfaceActivity extends Activity implements SurfacePlugin.WindowProtection {
    private NshView view;
    private native void nativeInstallPluginHost(boolean install);
    private native void nativeFolds(int[] geometry);
    private native void nativeWindowMode(boolean multiWindow, boolean pictureInPicture);
    private boolean secureWindow;
    private boolean privacyShield;
    private final java.util.Set<SurfacePlugin> protectedBy =
        java.util.Collections.newSetFromMap(new java.util.IdentityHashMap<>());
    private SurfaceFolds folds;
    // SurfacePHP runtime (NSH Android, libnsh.so): finish PHP app setup, then start
    // NSH on this view's live handle. `entryPath` is the staged app.php entry.
    // Returns false (with a logged diagnostic) if PHP/NSH startup fails.
    private native boolean startSurface(long handle, String entryPath);
    private final Map<String, SurfacePlugin> plugins = new HashMap<>();
    private final Map<String, Request> requests = new HashMap<>();
    private boolean pluginHostClosed;
    private static final int MAX_REQUESTS = 128;
    private static final long REQUEST_LIFETIME_MS = 300_000;

    private static final class Request {
        final String plugin;
        final String id = UUID.randomUUID().toString();
        final long expires = SystemClock.elapsedRealtime() + REQUEST_LIFETIME_MS;
        String result;

        Request(String plugin) {
            this.plugin = plugin;
        }
    }

    private static String error(String message) {
        return "{\"ok\":false,\"error\":" + JSONObject.quote(message) + "}";
    }

    private static String handle(Request request) {
        return "{\"ok\":true,\"value\":{\"request\":"
            + JSONObject.quote(request.id) + "}}";
    }

    private void loadPlugins() throws IOException {
        try (InputStream input = getAssets().open("surface-plugins.json")) {
            ByteArrayOutputStream output = new ByteArrayOutputStream();
            byte[] buffer = new byte[4096];
            int count;
            while ((count = input.read(buffer)) != -1) output.write(buffer, 0, count);
            JSONObject registry = new JSONObject(output.toString("UTF-8"));
            Iterator<String> ids = registry.keys();
            while (ids.hasNext()) {
                String id = ids.next();
                if (!id.matches("[a-z][a-z0-9_]{0,63}"))
                    throw new IllegalArgumentException("Invalid plugin id: " + id);
                Class<? extends SurfacePlugin> type = Class.forName(registry.getString(id))
                    .asSubclass(SurfacePlugin.class);
                plugins.put(id, type.getConstructor().newInstance());
            }
        } catch (FileNotFoundException absent) {
            // Older APKs and applications without optional Java plugins.
        } catch (JSONException | ReflectiveOperationException | RuntimeException | LinkageError failure) {
            throw new IOException("Invalid Android plugin registry", failure);
        }
    }

    private void expireRequests() {
        Iterator<Request> iterator = requests.values().iterator();
        long now = SystemClock.elapsedRealtime();
        while (iterator.hasNext()) {
            Request request = iterator.next();
            if (request.expires <= now) {
                iterator.remove();
            }
        }
    }

    private void complete(Request request, String result) {
        synchronized (requests) {
            if (requests.get(request.id) != request || request.result != null) return;
            request.result = result;
        }
    }

    private static String validateResult(JSONObject result) {
        if (result != null) {
            Object ok = result.opt("ok");
            if ((Boolean.TRUE.equals(ok) && result.has("value"))
                || (Boolean.FALSE.equals(ok) && result.opt("error") instanceof String)) {
                String json = result.toString();
                if (json != null) return json;
            }
        }
        return error("Invalid native plugin result envelope");
    }

    private String collect(Request request) {
        // Caller holds the request map lock.
        if (requests.get(request.id) != request) return error("Native plugin request expired");
        if (request.result == null) return "{\"ok\":true,\"value\":{\"done\":false}}";
        requests.remove(request.id);
        try {
            JSONObject result = new JSONObject(request.result);
            if (!result.getBoolean("ok")) return request.result;
            JSONObject value = new JSONObject().put("done", true).put("value", result.get("value"));
            return new JSONObject().put("ok", true).put("value", value).toString();
        } catch (JSONException invalid) {
            return error("Invalid native plugin result");
        }
    }

    // Called from JNI. Null means this id is not registered as a Java plugin.
    public byte[] dispatchSurfacePlugin(String id, String operation, byte[] json) {
        if (id.equals("$surface.nsh")) {
            try {
                if (operation.equals("exitApp")) {
                    runOnUiThread(() -> { if (view != null) SurfaceBridge.exitApp(view); });
                } else {
                    windowCommand(operation, new JSONArray(new String(json, StandardCharsets.UTF_8)));
                }
                return "{\"ok\":true,\"value\":null}".getBytes(StandardCharsets.UTF_8);
            } catch (JSONException | RuntimeException failure) {
                return error(failure.toString()).getBytes(StandardCharsets.UTF_8);
            }
        }
        SurfacePlugin plugin = plugins.get(id);
        if (plugin == null) return null;
        return dispatchPlugin(id, plugin, operation, json).getBytes(StandardCharsets.UTF_8);
    }

    private void updateProtection() {
        int secure = android.view.WindowManager.LayoutParams.FLAG_SECURE;
        if (secureWindow || privacyShield || !protectedBy.isEmpty()) getWindow().addFlags(secure);
        else getWindow().clearFlags(secure);
    }

    @Override public void setPluginProtection(SurfacePlugin owner, boolean enabled) {
        if (Looper.myLooper() != Looper.getMainLooper() || view == null || isDestroyed()
                || !plugins.containsValue(owner)) throw new IllegalStateException("Android plugin UI unavailable");
        if (enabled) protectedBy.add(owner);
        else protectedBy.remove(owner);
        updateProtection();
    }

    private void windowCommand(String operation, JSONArray args) throws JSONException {
        if (Looper.myLooper() != Looper.getMainLooper() || view == null || isDestroyed())
            throw new IllegalStateException("Android UI is unavailable");
        switch (operation) {
            case "keepAwake":
                view.setKeepScreenOn(args.getBoolean(0));
                return;
            case "preventScreenshots":
            case "privacyShield":
                if (operation.equals("privacyShield")) privacyShield = args.getBoolean(0);
                else secureWindow = args.getBoolean(0);
                updateProtection();
                return;
            case "brightness":
                android.view.WindowManager.LayoutParams params = getWindow().getAttributes();
                params.screenBrightness = args.isNull(0) ? -1f : (float) args.getDouble(0);
                getWindow().setAttributes(params);
                return;
            case "pictureInPicture":
                if (!getPackageManager().hasSystemFeature(PackageManager.FEATURE_PICTURE_IN_PICTURE)
                        || !enterPictureInPictureMode(new android.app.PictureInPictureParams.Builder()
                            .setAspectRatio(new android.util.Rational(args.getInt(0), args.getInt(1))).build()))
                    throw new IllegalStateException("Picture-in-picture not available");
                return;
            case "gestureExclusion":
                JSONArray areas = args.getJSONArray(0);
                java.util.List<android.graphics.Rect> rects = new java.util.ArrayList<>();
                float density = getResources().getDisplayMetrics().density;
                for (int i = 0; i < areas.length(); i++) {
                    JSONObject area = areas.getJSONObject(i);
                    double x = area.getDouble("x"), y = area.getDouble("y");
                    rects.add(new android.graphics.Rect((int)(x * density), (int)(y * density),
                        (int)Math.ceil((x + area.getDouble("width")) * density),
                        (int)Math.ceil((y + area.getDouble("height")) * density)));
                }
                view.setSystemGestureExclusionRects(rects);
                return;
            case "navigationBar":
            case "immersive":
                android.view.WindowInsetsController bars = getWindow().getInsetsController();
                if (bars == null) throw new IllegalStateException("Window not attached");
                boolean enabled = args.getBoolean(0);
                boolean immersive = operation.equals("immersive");
                int mask = immersive ? android.view.WindowInsets.Type.systemBars()
                    : android.view.WindowInsets.Type.navigationBars();
                if (immersive) bars.setSystemBarsBehavior(enabled
                    ? android.view.WindowInsetsController.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
                    : android.view.WindowInsetsController.BEHAVIOR_DEFAULT);
                if (immersive == enabled) bars.hide(mask); else bars.show(mask);
                return;
            default:
                throw new UnsupportedOperationException(operation);
        }
    }

    private String dispatchPlugin(String id, SurfacePlugin plugin, String operation, byte[] json) {
        final JSONObject payload;
        try {
            Object decoded = new JSONTokener(new String(json, StandardCharsets.UTF_8)).nextValue();
            // Surface Native::call's default empty PHP array encodes as [].
            if (decoded instanceof JSONObject) {
                payload = (JSONObject) decoded;
            } else if (decoded instanceof JSONArray && ((JSONArray) decoded).length() == 0) {
                payload = new JSONObject();
            } else {
                return error("Native plugin payload must be a JSON object");
            }
        } catch (JSONException invalid) {
            return error("Native plugin payload must be a JSON object");
        }

        final Request request;
        synchronized (requests) {
            if (pluginHostClosed) return error("Native plugin host is unavailable");
            expireRequests();
            if (operation.equals("poll")) {
                Object handle = payload.opt("request");
                Request existing = handle instanceof String ? requests.get(handle) : null;
                if (existing == null || !existing.plugin.equals(id))
                    return error("Unknown or expired native plugin request");
                return collect(existing);
            }
            if (requests.size() >= MAX_REQUESTS) return error("Native plugin request limit reached");
            request = new Request(id);
            requests.put(request.id, request);
        }

        boolean posted = new Handler(Looper.getMainLooper()).post(() -> {
            synchronized (requests) {
                expireRequests();
                if (requests.get(request.id) != request) return;
            }
            try {
                plugin.call(this, operation, payload, result -> {
                    try {
                        complete(request, validateResult(result));
                    } catch (RuntimeException invalid) {
                        complete(request, error("Invalid native plugin result"));
                    }
                });
            } catch (RuntimeException | LinkageError failure) {
                Log.e("SurfacePHP", "Android plugin call failed", failure);
                complete(request, error("Android plugin call failed"));
            }
        });
        if (!posted) {
            synchronized (requests) {
                requests.remove(request.id);
            }
            return error("Native plugin UI thread unavailable");
        }
        return handle(request);
    }

    private void removeTree(File file) throws IOException {
        if (Files.isSymbolicLink(file.toPath())) {
            Files.delete(file.toPath());
            return;
        }
        File[] children = file.listFiles();
        if (children != null) {
            for (File child : children) removeTree(child);
        }
        if (file.exists() && !file.delete())
            throw new IOException("Cannot remove " + file);
    }

    private void extract(String asset, File destination) throws IOException {
        String[] children = getAssets().list(asset);
        if (children != null && children.length > 0) {
            if (!destination.isDirectory() && !destination.mkdirs())
                throw new IOException("Cannot create " + destination);
            for (String child : children)
                extract(asset + "/" + child, new File(destination, child));
        } else {
            try (InputStream input = getAssets().open(asset);
                 FileOutputStream output = new FileOutputStream(destination)) {
                byte[] buffer = new byte[16384];
                int count;
                while ((count = input.read(buffer)) != -1)
                    output.write(buffer, 0, count);
            }
        }
    }

    private File prepareApplication() throws IOException {
        // Development builds often reuse versionCode. Identify the installed APK instead.
        long updated;
        try {
            updated = getPackageManager().getPackageInfo(getPackageName(),
                    PackageManager.PackageInfoFlags.of(0)).lastUpdateTime;
        } catch (PackageManager.NameNotFoundException error) {
            throw new IOException("Cannot identify installed APK", error);
        }
        File root = new File(getNoBackupFilesDir(), "surface-app");
        File current = new File(root, Long.toString(updated));
        if (new File(current, "app/main.php").isFile()
                && new File(current, "autoload.php").isFile()
                && new File(current, "vendor/autoload.php").isFile()) {
            return current;
        }

        // Only publish complete trees. A killed extraction is discarded on the next launch.
        removeTree(root);
        removeTree(new File(getCacheDir(), "surface-app"));
        File staging = new File(root, "staging");
        extract("surface-app", staging);
        Files.move(staging.toPath(), current.toPath(), java.nio.file.StandardCopyOption.ATOMIC_MOVE);
        return current;
    }

    @Override
    public void onCreate(Bundle state) {
        super.onCreate(state);
        Log.d("SurfacePHP", "Activity create");
        // Complete extraction before NSH starts its native render thread.
        File cache;
        try {
            cache = prepareApplication();
            Os.setenv("SURFACE_DATA_DIR", getFilesDir().getAbsolutePath(), true);
            Os.setenv("SURFACE_PLUGIN_DIR", getApplicationInfo().nativeLibraryDir, true);
            loadPlugins();
        } catch (IOException | ErrnoException error) {
            throw new IllegalStateException("Cannot extract SurfacePHP application", error);
        }
        // NSH backend (com.longbridge.nsh.Native in libnsh.so) creates its native
        // peer in NshView; constructing it loads libnsh.so.
        view = new NshView(new android.content.MutableContextWrapper(this));
        // Install the native plugin host before PHP/NSH start.
        nativeInstallPluginHost(true);
        SurfaceBridge.ownSystemBars(this, view);
        File project = new File(cache, "app/project");
        SurfaceBridge.useAppAssets(view, (project.isDirectory() ? project : new File(cache, "app")).getAbsolutePath());
        setContentView(view);
        folds = new SurfaceFolds(this, view, this::nativeFolds);
        nativeWindowMode(isInMultiWindowMode(), isInPictureInPictureMode());
        String entry = new File(cache, "app/main.php").getAbsolutePath();
        if (!startSurface(SurfaceBridge.handleOf(view), entry)) {
            throw new IllegalStateException("SurfacePHP failed to start PHP on the NSH backend");
        }
        handleIntent(getIntent());
    }

    private void handleIntent(Intent intent) {
        if (view == null || intent == null) return;
        view.handleNotificationIntent(intent);
        view.handleUrlSchemeIntent(intent);
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        handleIntent(intent);
    }

    @Override
    public void onBackPressed() {
        if (view == null || !view.handleBack()) super.onBackPressed();
    }

    @Override
    public void onMultiWindowModeChanged(boolean active, Configuration config) {
        super.onMultiWindowModeChanged(active, config);
        if (view != null) nativeWindowMode(active, isInPictureInPictureMode());
    }

    @Override
    public void onPictureInPictureModeChanged(boolean active, Configuration config) {
        super.onPictureInPictureModeChanged(active, config);
        if (view != null) nativeWindowMode(isInMultiWindowMode(), active);
    }

    @Override
    public void onConfigurationChanged(Configuration configuration) {
        super.onConfigurationChanged(configuration);
        Log.d("SurfacePHP", "Activity configuration changed without recreation");
    }

    @Override
    protected void onStop() {
        for (SurfacePlugin plugin : plugins.values()) {
            try {
                plugin.onHostStopped();
            } catch (RuntimeException failure) {
                Log.e("SurfacePHP", "Android plugin stop failed", failure);
            }
        }
        super.onStop();
    }

    @Override
    protected void onDestroy() {
        Log.d("SurfacePHP", "Activity destroy");
        if (folds != null) folds.close();
        if (view != null) {
            view.destroy();
            view = null;
        }
        synchronized (requests) {
            pluginHostClosed = true;
            requests.clear();
        }
        for (SurfacePlugin plugin : plugins.values()) {
            try {
                plugin.onHostDestroyed();
            } catch (RuntimeException | LinkageError failure) {
                Log.e("SurfacePHP", "Android plugin cleanup failed", failure);
            }
        }
        plugins.clear();
        protectedBy.clear();
        nativeInstallPluginHost(false);
        super.onDestroy();
    }

    @Override
    public void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        for (SurfacePlugin plugin : plugins.values()) {
            try {
                plugin.onActivityResult(requestCode, resultCode, data);
            } catch (RuntimeException failure) {
                Log.e("SurfacePHP", "Android plugin activity result failed", failure);
            }
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        for (SurfacePlugin plugin : plugins.values()) {
            try {
                plugin.onRequestPermissionsResult(requestCode, permissions, grantResults);
            } catch (RuntimeException failure) {
                Log.e("SurfacePHP", "Android plugin permission result failed", failure);
            }
        }
    }

}
