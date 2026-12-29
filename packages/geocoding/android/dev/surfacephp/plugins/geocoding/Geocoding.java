package dev.surfacephp.plugins.geocoding;

import android.app.Activity;
import android.location.Address;
import android.location.Geocoder;
import android.os.Handler;
import android.os.Looper;
import dev.surfacephp.app.SurfacePlugin;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.function.Consumer;
import org.json.JSONArray;
import org.json.JSONObject;

public final class Geocoding implements SurfacePlugin {
    private final Handler main = new Handler(Looper.getMainLooper());
    private Lookup active;

    private static JSONObject ok(Object value) {
        return new JSONObject(Map.of("ok", true, "value", value));
    }

    private static JSONObject error(String reason) {
        return new JSONObject(Map.of("ok", false, "error", reason));
    }

    private final class Lookup implements Geocoder.GeocodeListener, Runnable {
        private Consumer<JSONObject> complete;
        Lookup(Consumer<JSONObject> callback) { complete = callback; }

        void finish(JSONObject result) {
            if (active != this) return;
            active = null;
            main.removeCallbacks(this);
            Consumer<JSONObject> callback = complete;
            complete = null;
            callback.accept(result);
        }

        @Override public void run() { finish(error("timeout")); }
        @Override public void onError(String reason) { main.post(() -> finish(error("unavailable"))); }
        @Override public void onGeocode(List<Address> results) {
            JSONArray values = new JSONArray();
            for (Address a : results) {
                if (!a.hasLatitude() || !a.hasLongitude()) continue;
                String label = a.getMaxAddressLineIndex() >= 0 ? a.getAddressLine(0) : a.getFeatureName();
                values.put(new JSONObject(Map.of("latitude", a.getLatitude(), "longitude", a.getLongitude(),
                    "label", label == null ? "" : label, "countryCode", a.getCountryCode() == null ? "" : a.getCountryCode())));
                if (values.length() == 5) break;
            }
            main.post(() -> finish(ok(values)));
        }
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        if ("available".equals(op)) { done.accept(ok(Geocoder.isPresent())); return; }
        if ("cancel".equals(op)) {
            boolean pending = active != null;
            onHostStopped();
            done.accept(ok(pending));
            return;
        }
        if (active != null) { done.accept(error("busy")); return; }
        int timeout = args.optInt("timeoutMs");
        String address = args.optString("address", "");
        double lat = args.optDouble("latitude"), lon = args.optDouble("longitude");
        boolean search = "search".equals(op);
        if (timeout < 500 || timeout > 30000 || (search ? address.trim().isEmpty() || address.length() > 512
                : !"reverse".equals(op) || !(Math.abs(lat) <= 90 && Math.abs(lon) <= 180))) {
            done.accept(error("invalid")); return;
        }
        if (!Geocoder.isPresent()) { done.accept(error("unavailable")); return; }
        Locale locale = args.has("locale") ? Locale.forLanguageTag(args.optString("locale")) : Locale.getDefault();
        Lookup lookup = active = new Lookup(done);
        main.postDelayed(lookup, timeout);
        try {
            Geocoder service = new Geocoder(activity.getApplicationContext(), locale);
            if (search) service.getFromLocationName(address, 5, lookup);
            else service.getFromLocation(lat, lon, 5, lookup);
        } catch (RuntimeException failure) {
            lookup.finish(error("unavailable"));
        }
    }

    @Override public void onHostStopped() { if (active != null) active.finish(error("cancelled")); }
    @Override public void onHostDestroyed() { onHostStopped(); }
}
