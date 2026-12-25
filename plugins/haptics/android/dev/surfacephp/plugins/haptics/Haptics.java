package dev.surfacephp.plugins.haptics;

import android.app.Activity;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.os.VibratorManager;
import android.view.HapticFeedbackConstants;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

public final class Haptics implements SurfacePlugin {
    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        JSONObject response = new JSONObject();
        try {
            if (!activity.hasWindowFocus()) {
                throw new IllegalStateException("Haptics requires a focused application window");
            }
            boolean value;
            switch (operation) {
                case "feedback":
                    value = activity.getWindow().getDecorView()
                        .performHapticFeedback(HapticFeedbackConstants.VIRTUAL_KEY);
                    break;
                case "pattern":
                case "vibrate":
                    VibratorManager manager = activity.getSystemService(VibratorManager.class);
                    Vibrator vibrator = manager == null ? null : manager.getDefaultVibrator();
                    int amplitude = VibrationEffect.DEFAULT_AMPLITUDE;
                    if (payload.has("amplitude")) {
                        Object level = payload.get("amplitude");
                        if (!(level instanceof Integer) || (int) level < 1 || (int) level > 255) {
                            throw new IllegalArgumentException("Amplitude must be 1 to 255");
                        }
                        amplitude = (int) level;
                    }
                    VibrationEffect effect = operation.equals("pattern")
                        ? waveform(payload.getJSONArray("timings"), amplitude)
                        : VibrationEffect.createOneShot(duration(payload.opt("milliseconds")), amplitude);
                    value = vibrator != null && vibrator.hasVibrator()
                        && (amplitude == VibrationEffect.DEFAULT_AMPLITUDE || vibrator.hasAmplitudeControl());
                    if (value) {
                        vibrator.vibrate(effect);
                    }
                    break;
                default:
                    throw new IllegalArgumentException("Unknown haptics operation");
            }
            response.put("ok", true).put("value", value);
        } catch (RuntimeException | JSONException error) {
            response = failure(error);
        }
        complete.accept(response);
    }

    private static int duration(Object value) {
        if (!(value instanceof Integer) || (int) value < 1 || (int) value > 1000) {
            throw new IllegalArgumentException("Duration must be an integer from 1 to 1000");
        }
        return (int) value;
    }

    private static VibrationEffect waveform(JSONArray input, int amplitude) throws JSONException {
        int count = input.length();
        if (count > 31 || count % 2 != 1) throw new IllegalArgumentException("Invalid vibration pattern");
        long[] times = new long[count];
        int[] amplitudes = new int[count];
        int total = 0;
        for (int i = 0; i < count; i++) {
            int ms = duration(input.get(i));
            total += ms;
            if (total > 5000) throw new IllegalArgumentException("Pattern exceeds five seconds");
            times[i] = ms;
            amplitudes[i] = i % 2 == 0 ? amplitude : 0;
        }
        return VibrationEffect.createWaveform(times, amplitudes, -1);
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
