package dev.surfacephp.plugins.notifications;

import android.Manifest;
import android.app.Activity;
import android.app.Application;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.content.pm.PackageManager;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class NotificationsPlugin implements SurfacePlugin {
    private static int serial;
    private int permissionCode;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable timeout = () -> finish(error("Notification permission timed out"));
    private static final String CHANNEL = "surface_local";
    private Consumer<JSONObject> pending;
    private Activity owner;
    private String title;
    private String body;
    private final Application.ActivityLifecycleCallbacks lifecycle = new Application.ActivityLifecycleCallbacks() {
        @Override public void onActivityCreated(Activity activity, Bundle state) {}
        @Override public void onActivityStarted(Activity activity) {}
        @Override public void onActivityResumed(Activity activity) {}
        @Override public void onActivityPaused(Activity activity) {}
        @Override public void onActivitySaveInstanceState(Activity activity, Bundle state) {}
        @Override public void onActivityStopped(Activity activity) {
            if (activity == owner) finish(declined());
        }
        @Override public void onActivityDestroyed(Activity activity) {
            if (activity == owner) finish(declined());
        }
    };

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        if (!operation.equals("show")) {
            complete.accept(error("Unknown notifications operation"));
            return;
        }
        if (pending != null || !activity.hasWindowFocus()) {
            complete.accept(error("Notifications require an active foreground Activity"));
            return;
        }
        Object requestedTitle = payload.opt("title");
        Object requestedBody = payload.opt("body");
        if (!(requestedTitle instanceof String) || !(requestedBody instanceof String)
                || ((String) requestedTitle).trim().isEmpty()) {
            complete.accept(error("A nonempty title and a text body are required"));
            return;
        }
        pending = complete;
        owner = activity;
        title = (String) requestedTitle;
        body = (String) requestedBody;
        activity.registerActivityLifecycleCallbacks(lifecycle);
        authorize(activity);
    }

    private void authorize(Activity activity) {
        try {
            if (activity.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                permissionCode = 0x7400 | (++serial & 0xff);
                ui.postDelayed(timeout, 120_000);
                activity.requestPermissions(new String[]{Manifest.permission.POST_NOTIFICATIONS}, permissionCode);
            } else {
                post(activity);
            }
        } catch (RuntimeException failure) {
            finish(error("Notification permission request failed"));
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        if (requestCode != permissionCode || pending == null) return;
        Activity activity = owner;
        if (grantResults.length != 1 || permissions.length != 1 || !Manifest.permission.POST_NOTIFICATIONS.equals(permissions[0])
                || grantResults[0] != PackageManager.PERMISSION_GRANTED || activity.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS)
                != PackageManager.PERMISSION_GRANTED) {
            finish(declined());
            return;
        }
        post(activity);
    }

    private void post(Activity activity) {
        try {
            NotificationManager manager = activity.getSystemService(NotificationManager.class);
            manager.createNotificationChannel(new NotificationChannel(CHANNEL, "Local notifications",
                NotificationManager.IMPORTANCE_DEFAULT));
            if (!manager.areNotificationsEnabled()
                    || manager.getNotificationChannel(CHANNEL).getImportance() == NotificationManager.IMPORTANCE_NONE) {
                finish(error("Notifications are disabled"));
                return;
            }
            Notification notification = new Notification.Builder(activity, CHANNEL)
                .setSmallIcon(android.R.drawable.ic_dialog_info)
                .setContentTitle(title)
                .setContentText(body)
                .setStyle(new Notification.BigTextStyle().bigText(body))
                .setAutoCancel(true)
                .build();
            manager.notify(java.util.UUID.randomUUID().toString(), 1, notification);
            finish(new JSONObject().put("ok", true).put("value", true));
        } catch (JSONException | RuntimeException failure) {
            finish(error("Could not post notification"));
        }
    }

    private void finish(JSONObject result) {
        if (pending == null) return;
        ui.removeCallbacks(timeout);
        Consumer<JSONObject> complete = pending;
        pending = null;
        try { owner.unregisterActivityLifecycleCallbacks(lifecycle); } catch (RuntimeException ignored) {}
        owner = null;
        title = null;
        body = null;
        complete.accept(result);
    }

    @Override public void onHostDestroyed() { finish(declined()); }

    private static JSONObject error(String message) {
        try {
            return new JSONObject().put("ok", false).put("error", message);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    private static JSONObject declined() {
        try {
            return new JSONObject().put("ok", true).put("value", false);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }
}
