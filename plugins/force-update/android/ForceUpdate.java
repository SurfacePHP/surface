package dev.surfacephp.plugins.force_update;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.content.Intent;
import android.net.Uri;
import android.content.ActivityNotFoundException;

public final class ForceUpdate implements SurfacePlugin {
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
            String id = a.getPackageName();
            if ("check".equals(op)) {
                long minimum = p.getLong("minimum");
                if (minimum < 1) throw new IllegalArgumentException("Invalid minimum version");
                long installed = a.getPackageManager().getPackageInfo(id, 0).getLongVersionCode();
                reply(done, new JSONObject().put("installed", installed).put("minimum", minimum)
                    .put("required", installed < minimum), null);
            } else if ("openStore".equals(op)) {
                try {
                    a.startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse("market://details?id=" + id))
                        .setPackage("com.android.vending"));
                } catch (ActivityNotFoundException unavailable) {
                    a.startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse("https://play.google.com/store/apps/details?id=" + id)));
                }
                reply(done, true, null);
            } else throw new IllegalArgumentException("Unknown operation");
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }

}
