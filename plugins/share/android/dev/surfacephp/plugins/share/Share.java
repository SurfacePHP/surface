package dev.surfacephp.plugins.share;

import android.app.Activity;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.ClipData;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import android.webkit.MimeTypeMap;
import java.io.File;
import java.io.IOException;
import java.util.ArrayList;
import java.util.UUID;
import org.json.JSONArray;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class Share implements SurfacePlugin {
    private final Handler main = new Handler(Looper.getMainLooper());
    private Choice current;
    private int nextCode = 4710;

    private final class Choice extends BroadcastReceiver {
        final Activity activity;
        final Consumer<JSONObject> complete;
        final int code;
        final String action;
        final Runnable timeout = () -> finish(null, new IllegalStateException("Share chooser timed out"));
        final Runnable dismissed = () -> finish(null, null);
        PendingIntent result;
        boolean registered;

        Choice(Activity activity, Consumer<JSONObject> complete) {
            this.activity = activity;
            this.complete = complete;
            code = nextCode++;
            if (nextCode >= 4810) nextCode = 4710;
            action = activity.getPackageName() + ".share." + UUID.randomUUID();
        }

        void start(Intent send) {
            try {
                activity.registerReceiver(this, new IntentFilter(action), Context.RECEIVER_NOT_EXPORTED);
                registered = true;
                // The system appends EXTRA_CHOSEN_COMPONENT. Scope this mutable, one-shot
                // callback to the current app and the current chooser only.
                result = PendingIntent.getBroadcast(activity, code, new Intent(action).setPackage(activity.getPackageName()),
                    PendingIntent.FLAG_ONE_SHOT | PendingIntent.FLAG_MUTABLE);
                activity.startActivityForResult(Intent.createChooser(send, null, result.getIntentSender()), code);
                main.postDelayed(timeout, 240_000);
            } catch (RuntimeException failure) {
                finish(null, failure);
            }
        }

        @Override public void onReceive(Context context, Intent intent) {
            if (!action.equals(intent.getAction())) return;
            ComponentName target = intent.getParcelableExtra(Intent.EXTRA_CHOSEN_COMPONENT, ComponentName.class);
            finish(target == null ? null : target.getPackageName(), null);
        }

        void finish(String target, Exception error) {
            if (current != this) return;
            current = null;
            main.removeCallbacks(timeout);
            main.removeCallbacks(dismissed);
            if (result != null) result.cancel();
            if (registered) activity.unregisterReceiver(this);
            if (error != null) {
                complete.accept(failure(error));
                return;
            }
            try {
                complete.accept(new JSONObject().put("ok", true)
                    .put("value", target == null ? JSONObject.NULL : target));
            } catch (JSONException invalid) {
                complete.accept(failure(invalid));
            }
        }
    }

    @Override public void onActivityResult(int code, int result, Intent data) {
        if (current != null && current.code == code) {
            // A chosen-component broadcast can arrive just after the Activity result.
            main.postDelayed(current.dismissed, 600);
        }
    }

    public void onHostDestroyed() {
        if (current != null) current.finish(null, new IllegalStateException("Share host destroyed"));
    }

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject response = new JSONObject();
        try {
            if (!activity.hasWindowFocus()) {
                throw new IllegalStateException("Sharing requires a focused application window");
            }
            Intent send;
            boolean choose = "chooseText".equals(operation) || "chooseFiles".equals(operation);
            if (current != null) throw new IllegalStateException("Share chooser already open");
            if ("files".equals(operation) || "chooseFiles".equals(operation)) {
                send = files(activity, payload.getJSONArray("paths"));
            } else if (("text".equals(operation) || "chooseText".equals(operation)) && payload.opt("text") instanceof String) {
                String text = payload.getString("text");
                if (choose && (text.trim().isEmpty() || text.indexOf(0) >= 0
                        || text.getBytes(java.nio.charset.StandardCharsets.UTF_8).length > 16384)) {
                    throw new IllegalArgumentException("Expected a nonempty message of at most 16 KiB");
                }
                send = new Intent(Intent.ACTION_SEND).setType("text/plain");
                send.putExtra(Intent.EXTRA_TEXT, text);
            } else {
                throw new IllegalArgumentException("Invalid share operation or payload");
            }
            if (choose) {
                current = new Choice(activity, complete);
                current.start(send);
                return;
            }
            activity.startActivity(Intent.createChooser(send, null));
            response.put("ok", true).put("value", true);
        } catch (RuntimeException | JSONException | IOException error) {
            response = failure(error);
        }
        complete.accept(response);
    }

    private Intent files(Activity activity, JSONArray paths) throws JSONException, IOException {
        if (paths.length() < 1 || paths.length() > 32) throw new IllegalArgumentException("Invalid file count");
        String root = activity.getFilesDir().getCanonicalPath() + "/";
        String cache = activity.getCacheDir().getCanonicalPath() + "/";
        ArrayList<Uri> uris = new ArrayList<>();
        String type = null;
        for (int i = 0; i < paths.length(); i++) {
            File file = new File(paths.getString(i)).getCanonicalFile();
            String path = file.getPath();
            if ((!path.startsWith(root) && !path.startsWith(cache)) || !file.isFile()) {
                throw new IllegalArgumentException("Expected a private application file");
            }
            Uri uri = new Uri.Builder().scheme("content").authority(activity.getPackageName() + ".files")
                .appendPath(path).build();
            uris.add(uri);
            String name = file.getName();
            String extension = name.substring(name.lastIndexOf('.') + 1).toLowerCase(java.util.Locale.ROOT);
            String mime = MimeTypeMap.getSingleton().getMimeTypeFromExtension(extension);
            if (mime == null) mime = "application/octet-stream";
            if (type == null) type = mime;
            else if (!type.equals(mime)) type = type.startsWith("image/") && mime.startsWith("image/") ? "image/*" : "*/*";
        }
        Intent send = new Intent(uris.size() == 1 ? Intent.ACTION_SEND : Intent.ACTION_SEND_MULTIPLE);
        send.setType(type).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        ClipData clip = ClipData.newRawUri("attachment", uris.get(0));
        for (int i = 1; i < uris.size(); i++) clip.addItem(new ClipData.Item(uris.get(i)));
        send.setClipData(clip);
        if (uris.size() == 1) send.putExtra(Intent.EXTRA_STREAM, uris.get(0));
        else send.putParcelableArrayListExtra(Intent.EXTRA_STREAM, uris);
        return send;
    }

    private JSONObject failure(Exception error) {
        try {
            return new JSONObject().put("ok", false).put("error",
                error.getMessage() == null ? error.getClass().getSimpleName() : error.getMessage());
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }
}
