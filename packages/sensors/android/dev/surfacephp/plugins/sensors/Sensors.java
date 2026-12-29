package dev.surfacephp.plugins.sensors;

import android.app.Activity;
import android.hardware.Sensor;
import android.hardware.SensorEvent;
import android.hardware.SensorEventListener;
import android.hardware.SensorManager;
import android.os.Handler;
import android.os.Looper;
import dev.surfacephp.app.SurfacePlugin;
import java.util.Map;
import java.util.function.Consumer;
import org.json.JSONObject;

public final class Sensors implements SurfacePlugin {
    private final Handler main = new Handler(Looper.getMainLooper());
    private Sample active;

    private static JSONObject ok(Object value) {
        return new JSONObject(Map.of("ok", true, "value", value));
    }

    private static JSONObject error(String reason) {
        return new JSONObject(Map.of("ok", false, "error", reason));
    }

    private final class Sample implements SensorEventListener, Runnable {
        final SensorManager manager;
        final Consumer<JSONObject> complete;

        Sample(SensorManager manager, Consumer<JSONObject> complete) {
            this.manager = manager;
            this.complete = complete;
        }

        void finish(JSONObject result) {
            if (active != this) return;
            active = null;
            main.removeCallbacks(this);
            manager.unregisterListener(this);
            complete.accept(result);
        }

        @Override public void onAccuracyChanged(Sensor sensor, int accuracy) {}
        @Override public void run() { finish(error("timeout")); }

        @Override public void onSensorChanged(SensorEvent event) {
            float[] v = event.values;
            if (v.length < 3 || !Float.isFinite(v[0]) || !Float.isFinite(v[1]) || !Float.isFinite(v[2])) {
                finish(error("unavailable"));
                return;
            }
            finish(ok(Map.of("x", v[0], "y", v[1], "z", v[2])));
        }
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        if ("cancel".equals(op)) {
            boolean pending = active != null;
            onHostStopped();
            done.accept(ok(pending));
            return;
        }
        SensorManager manager = activity.getSystemService(SensorManager.class);
        Sensor accel = manager == null ? null : manager.getDefaultSensor(Sensor.TYPE_ACCELEROMETER);
        Sensor gyro = manager == null ? null : manager.getDefaultSensor(Sensor.TYPE_GYROSCOPE);
        if ("available".equals(op)) {
            done.accept(ok(Map.of("accelerometer", accel != null, "gyroscope", gyro != null)));
            return;
        }
        String kind = args.optString("sensor");
        int timeout = args.optInt("timeoutMs");
        if (!"read".equals(op) || timeout < 100 || timeout > 10000
                || !("accelerometer".equals(kind) || "gyroscope".equals(kind))) {
            done.accept(error("invalid")); return;
        }
        if (active != null) { done.accept(error("busy")); return; }
        Sensor sensor = "accelerometer".equals(kind) ? accel : gyro;
        if (sensor == null) { done.accept(error("unavailable")); return; }
        Sample sample = active = new Sample(manager, done);
        main.postDelayed(sample, timeout);
        try {
            if (!manager.registerListener(sample, sensor, SensorManager.SENSOR_DELAY_NORMAL, main)) {
                sample.finish(error("unavailable"));
            }
        } catch (RuntimeException failure) {
            sample.finish(error("unavailable"));
        }
    }

    @Override public void onHostStopped() { if (active != null) active.finish(error("cancelled")); }
    @Override public void onHostDestroyed() { onHostStopped(); }
}
