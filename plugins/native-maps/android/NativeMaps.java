package dev.surfacephp.plugins.native_maps;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.content.Intent;
import android.net.Uri;

public final class NativeMaps implements SurfacePlugin {
    private android.app.Dialog map;

    @Override public void onHostStopped() {
        if (map != null) map.dismiss();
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
            String uri;
            if ("search".equals(op)) {
                uri = "geo:0,0?q=" + Uri.encode(p.getString("query"));
            } else {
                double lat = p.getDouble("latitude"), lon = p.getDouble("longitude");
                if (!(Math.abs(lat) <= 90 && Math.abs(lon) <= 180)) throw new IllegalArgumentException("Invalid coordinates");
                String point = lat + "," + lon;
                if ("open".equals(op)) {
                    if (map != null) throw new IllegalStateException("Map already open");
                    if (!(p.get("latitude") instanceof Number) || !(p.get("longitude") instanceof Number)
                        || !(p.get("zoom") instanceof Integer) || p.getInt("zoom") < 2 || p.getInt("zoom") > 19
                        || Math.abs(lat) > 85.05112878 || !(p.get("label") instanceof String))
                        throw new IllegalArgumentException("Invalid map arguments");
                    MapView view = new MapView(a, lat, lon, p.getInt("zoom"));
                    android.app.Dialog dialog = view.dialog(a, p.getString("label"));
                    dialog.setOnDismissListener(ignored -> {
                        view.stop();
                        map = null;
                    });
                    dialog.show();
                    map = dialog;
                    reply(done, true, null);
                    return;
                } else if ("show".equals(op)) {
                    String label = p.optString("label");
                    uri = "geo:" + point + "?q=" + Uri.encode(point + (label.isEmpty() ? "" : "(" + label + ")"));
                } else if ("directions".equals(op)) {
                    uri = "https://www.google.com/maps/dir/?api=1&destination=" + Uri.encode(point);
                } else throw new IllegalArgumentException("Unknown operation");
            }
            a.startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(uri)));
            reply(done, true, null);
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }

}
