package dev.surfacephp.plugins.location;

import android.Manifest;
import android.app.Activity;
import android.app.Application;
import android.content.Intent;
import android.provider.Settings;
import android.content.pm.PackageManager;
import android.location.Location;
import android.location.LocationManager;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.Handler;
import android.os.Looper;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class LocationPlugin implements SurfacePlugin {
    private static int serial;
    private int settingsCode, permissionCode;
    private Consumer<JSONObject> enabling;
    private LocationManager requested;
    private final Runnable settingsTimeout = () -> finishSettings(error("Location settings timed out"));

    @Override public void onActivityResult(int code, int result, Intent data) {
        if (code != settingsCode || enabling == null) return;
        try {
            finishSettings(enabled(requested.isLocationEnabled()));
        } catch (RuntimeException failure) {
            finishSettings(error("Location settings unavailable"));
        }
    }

    private void finishSettings(JSONObject result) {
        if (enabling == null) return;
        Consumer<JSONObject> done = enabling;
        enabling = null;
        requested = null;
        handler.removeCallbacks(settingsTimeout);
        done.accept(result);
    }

    private static final long TIMEOUT_MS = 30_000;
    private final Handler handler = new Handler(Looper.getMainLooper());
    private Consumer<JSONObject> pending;
    private Activity owner;
    private CancellationSignal cancellation;
    private boolean resumed;
    private boolean authorized;
    private final Runnable timeout = () -> finish(error("Location request timed out"));
    private final Application.ActivityLifecycleCallbacks lifecycle = new Application.ActivityLifecycleCallbacks() {
        @Override public void onActivityCreated(Activity activity, Bundle state) {}
        @Override public void onActivityStarted(Activity activity) {}
        @Override public void onActivityResumed(Activity activity) {
            if (activity == owner) {
                resumed = true;
                if (authorized && cancellation == null) locate(activity);
            }
        }
        @Override public void onActivitySaveInstanceState(Activity activity, Bundle state) {}
        @Override public void onActivityPaused(Activity activity) {
            if (activity == owner) {
                resumed = false;
                if (cancellation != null) finish(declined());
            }
        }
        @Override public void onActivityStopped(Activity activity) {
            if (activity == owner) finish(declined());
        }
        @Override public void onActivityDestroyed(Activity activity) {
            if (activity == owner) finish(declined());
        }
    };

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        if ("requestEnable".equals(operation)) {
            if (enabling != null || pending != null) {
                complete.accept(error("Location request pending"));
                return;
            }
            enabling = complete;
            try {
                requested = activity.getSystemService(LocationManager.class);
                if (requested.isLocationEnabled()) {
                    finishSettings(enabled(true));
                    return;
                }
                settingsCode = 0x7100 | (++serial & 0xff);
                handler.postDelayed(settingsTimeout, 120_000);
                activity.startActivityForResult(new Intent(Settings.ACTION_LOCATION_SOURCE_SETTINGS), settingsCode);
            } catch (RuntimeException unavailable) {
                finishSettings(error("Location settings unavailable"));
            }
            return;
        }
        if (!operation.equals("current")) {
            complete.accept(error("Unknown location operation"));
            return;
        }
        if (pending != null || enabling != null || !activity.hasWindowFocus()) {
            complete.accept(error("Location requires an active foreground Activity"));
            return;
        }
        owner = activity;
        pending = complete;
        resumed = true;
        activity.registerActivityLifecycleCallbacks(lifecycle);
        authorize(activity);
    }

    private boolean permitted(Activity activity) {
        return activity.checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED
            || activity.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED;
    }

    private void authorize(Activity activity) {
        try {
            if (permitted(activity)) {
                beginLocation(activity);
            } else {
                permissionCode = 0x7200 | (++serial & 0xff);
                handler.postDelayed(timeout, 120_000);
                activity.requestPermissions(new String[]{
                    Manifest.permission.ACCESS_COARSE_LOCATION, Manifest.permission.ACCESS_FINE_LOCATION
                }, permissionCode);
            }
        } catch (RuntimeException failure) {
            finish(error("Location permission request failed"));
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        if (requestCode != permissionCode || pending == null || authorized) return;
        Activity activity = owner;
        if (grantResults.length == 0 || permissions.length != grantResults.length || !permitted(activity)) {
            finish(declined());
            return;
        }
        beginLocation(activity);
    }

    private void beginLocation(Activity activity) {
        authorized = true;
        handler.removeCallbacks(timeout);
        handler.postDelayed(timeout, TIMEOUT_MS);
        if (resumed) locate(activity);
    }

    private void locate(Activity activity) {
        try {
            LocationManager manager = activity.getSystemService(LocationManager.class);
            if (!manager.isLocationEnabled()) {
                finish(error("Location services are disabled"));
                return;
            }
            String provider;
            if (manager.isProviderEnabled(LocationManager.FUSED_PROVIDER)) {
                provider = LocationManager.FUSED_PROVIDER;
            } else if (activity.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
                    && manager.isProviderEnabled(LocationManager.GPS_PROVIDER)) {
                provider = LocationManager.GPS_PROVIDER;
            } else if (manager.isProviderEnabled(LocationManager.NETWORK_PROVIDER)) {
                provider = LocationManager.NETWORK_PROVIDER;
            } else {
                finish(error("No suitable location provider is enabled"));
                return;
            }
            CancellationSignal request = new CancellationSignal();
            cancellation = request;
            manager.getCurrentLocation(provider, request, activity.getMainExecutor(), location -> {
                if (cancellation == request) receive(location);
            });
        } catch (RuntimeException failure) {
            finish(error("Could not request location"));
        }
    }

    private void receive(Location location) {
        if (location == null) {
            finish(error("Current location is unavailable"));
            return;
        }
        if (!Double.isFinite(location.getLatitude()) || Math.abs(location.getLatitude()) > 90
                || !Double.isFinite(location.getLongitude()) || Math.abs(location.getLongitude()) > 180
                || location.getTime() <= 0 || (location.hasAccuracy()
                    && (!Float.isFinite(location.getAccuracy()) || location.getAccuracy() < 0))) {
            finish(error("Invalid location received"));
            return;
        }
        try {
            JSONObject value = new JSONObject()
                .put("latitude", location.getLatitude())
                .put("longitude", location.getLongitude())
                .put("accuracy", location.hasAccuracy() ? location.getAccuracy() : JSONObject.NULL)
                .put("timestamp", location.getTime());
            finish(new JSONObject().put("ok", true).put("value", value));
        } catch (JSONException failure) {
            finish(error("Invalid location received"));
        }
    }

    private void finish(JSONObject result) {
        if (pending == null) return;
        Consumer<JSONObject> complete = pending;
        pending = null;
        resumed = false;
        authorized = false;
        handler.removeCallbacks(timeout);
        if (cancellation != null) {
            CancellationSignal request = cancellation;
            cancellation = null;
            try { request.cancel(); } catch (RuntimeException ignored) {}
        }
        Activity activity = owner;
        owner = null;
        try { activity.unregisterActivityLifecycleCallbacks(lifecycle); } catch (RuntimeException ignored) {}
        complete.accept(result);
    }

    @Override public void onHostDestroyed() {
        finishSettings(error("Location host destroyed"));
        finish(declined());
    }

    private static JSONObject error(String message) {
        try {
            return new JSONObject().put("ok", false).put("error", message);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    private static JSONObject declined() {
        return enabled(false);
    }

    private static JSONObject enabled(boolean value) {
        try {
            return new JSONObject().put("ok", true).put("value", value);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }
}
