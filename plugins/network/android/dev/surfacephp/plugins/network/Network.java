package dev.surfacephp.plugins.network;

import android.app.Activity;
import android.net.ConnectivityManager;
import android.net.NetworkCapabilities;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONArray;
import org.json.JSONObject;

public final class Network implements SurfacePlugin {
    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        try {
            if (!operation.equals("status")) {
                complete.accept(new JSONObject().put("ok", false).put("error", "Unknown operation"));
                return;
            }
            ConnectivityManager manager = activity.getSystemService(ConnectivityManager.class);
            if (manager == null) throw new IllegalStateException();
            android.net.Network active = manager.getActiveNetwork();
            NetworkCapabilities caps = active == null ? null : manager.getNetworkCapabilities(active);
            JSONArray transports = new JSONArray();
            if (caps != null) {
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)) transports.put("wifi");
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)) transports.put("cellular");
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET)) transports.put("ethernet");
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_VPN)) transports.put("vpn");
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_BLUETOOTH)) transports.put("bluetooth");
            }
            JSONObject value = new JSONObject()
                .put("connected", caps != null)
                .put("internet", caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET))
                .put("validated", caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED))
                .put("metered", caps == null ? JSONObject.NULL : !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_METERED))
                .put("transports", transports);
            complete.accept(new JSONObject().put("ok", true).put("value", value));
        } catch (Exception failure) {
            complete.accept(error());
        }
    }

    private JSONObject error() {
        try {
            return new JSONObject().put("ok", false).put("error", "Cannot read network status");
        } catch (org.json.JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }
}
