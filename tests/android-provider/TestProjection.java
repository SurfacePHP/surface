package dev.surfacephp.fixture;

import android.app.Activity;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.Service;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.pm.ServiceInfo;
import android.hardware.display.DisplayManager;
import android.hardware.display.VirtualDisplay;
import android.media.projection.MediaProjection;
import android.media.projection.MediaProjectionConfig;
import android.media.projection.MediaProjectionManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.IBinder;
import android.util.Log;

/** Disposable Android 15 emulator only. The virtual display has no output surface. */
public final class TestProjection extends Activity {
    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        if (Build.VERSION.SDK_INT < 35 || !Build.MODEL.contains("sdk_gphone")) {
            finish();
            return;
        }
        startActivityForResult(getSystemService(MediaProjectionManager.class)
                .createScreenCaptureIntent(MediaProjectionConfig.createConfigForDefaultDisplay()), 1);
    }

    // Stop without opening another Activity over the window under test.
    public static final class Stop extends BroadcastReceiver {
        @Override public void onReceive(Context context, Intent intent) {
            context.stopService(new Intent(context, Session.class));
        }
    }

    @Override protected void onActivityResult(int request, int result, Intent data) {
        if (request == 1 && result == RESULT_OK && data != null) {
            startForegroundService(new Intent(this, Session.class).putExtra("grant", data));
        }
        finish();
    }

    public static final class Session extends Service {
        private MediaProjection projection;
        private VirtualDisplay display;
        private final Handler handler = new Handler(android.os.Looper.getMainLooper());

        @Override public int onStartCommand(Intent intent, int flags, int id) {
            getSystemService(NotificationManager.class).createNotificationChannel(
                new NotificationChannel("probe", "Test projection", NotificationManager.IMPORTANCE_LOW));
            Notification notice = new Notification.Builder(this, "probe")
                .setContentTitle("Surface test projection").setSmallIcon(android.R.drawable.ic_menu_view).build();
            startForeground(1, notice, ServiceInfo.FOREGROUND_SERVICE_TYPE_MEDIA_PROJECTION);
            projection = getSystemService(MediaProjectionManager.class)
                .getMediaProjection(Activity.RESULT_OK, intent.getParcelableExtra("grant", Intent.class));
            projection.registerCallback(new MediaProjection.Callback() {
                @Override public void onStop() { stopSelf(); }
            }, handler);
            // No frame is acquired, persisted or transmitted.
            display = projection.createVirtualDisplay("probe", 128, 128, 160,
                DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR, null, null, handler);
            if (display == null) throw new IllegalStateException("No projection");
            Log.i("SurfaceFixture", "Projection ready");
            handler.postDelayed(this::stopSelf, 30000);
            return START_NOT_STICKY;
        }

        @Override public void onDestroy() {
            handler.removeCallbacksAndMessages(null);
            if (display != null) display.release();
            if (projection != null) projection.stop();
            Log.i("SurfaceFixture", "Projection stopped");
            super.onDestroy();
        }

        @Override public IBinder onBind(Intent intent) { return null; }
    }
}
