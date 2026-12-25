package dev.surfacephp.plugins.shortcuts;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.content.Intent;
import android.content.pm.ShortcutManager;
import android.content.pm.ShortcutInfo;
import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.graphics.drawable.Drawable;
import android.graphics.drawable.Icon;
import java.util.Collections;
import org.json.JSONArray;

public final class Shortcuts implements SurfacePlugin {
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
            ShortcutManager manager = a.getSystemService(ShortcutManager.class);
            String key = "surface.shortcut";
            switch (op) {
                case "pin":
                case "set":
                    boolean pin = "pin".equals(op);
                    if (pin && !manager.isRequestPinShortcutSupported()) {
                        reply(done, false, null);
                        break;
                    }
                    String id = p.getString("id");
                    Intent intent = new Intent(a, a.getClass()).setAction(Intent.ACTION_VIEW).putExtra(key, id);
                    Drawable icon = a.getApplicationInfo().loadIcon(a.getPackageManager()).mutate();
                    int size = Math.min(192, manager.getIconMaxWidth());
                    Bitmap bitmap = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888);
                    icon.setBounds(0, 0, size, size);
                    icon.draw(new Canvas(bitmap));
                    ShortcutInfo item = new ShortcutInfo.Builder(a, id).setShortLabel(p.getString("label"))
                        .setIcon(Icon.createWithBitmap(bitmap)).setIntent(intent).build();
                    reply(done, pin ? manager.requestPinShortcut(item, null)
                        : manager.addDynamicShortcuts(Collections.singletonList(item)), null);
                    break;
                case "remove":
                    manager.removeDynamicShortcuts(Collections.singletonList(p.getString("id")));
                    reply(done, true, null);
                    break;
                case "ids":
                    JSONArray ids = new JSONArray();
                    for (ShortcutInfo entry : manager.getDynamicShortcuts()) ids.put(entry.getId());
                    reply(done, ids, null);
                    break;
                case "take":
                    String launch = a.getIntent().getStringExtra(key);
                    a.getIntent().removeExtra(key);
                    reply(done, launch, null);
                    break;
                default: throw new IllegalArgumentException("Unknown operation");
            }
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }

}
