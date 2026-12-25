package dev.surfacephp.plugins.biometrics;

import android.app.Activity;
import android.hardware.biometrics.BiometricManager;
import android.hardware.biometrics.BiometricPrompt;
import android.os.CancellationSignal;
import android.os.Handler;
import android.os.Looper;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;

public final class BiometricsPlugin implements SurfacePlugin {
    private static final int AUTHENTICATORS = BiometricManager.Authenticators.BIOMETRIC_STRONG;
    private final Handler handler = new Handler(Looper.getMainLooper());
    private CancellationSignal pending;
    private Consumer<JSONObject> completion;
    private Runnable timeout;

    @Override
    public void call(Activity activity, String operation, JSONObject payload,
                     Consumer<JSONObject> complete) {
        switch (operation) {
            case "isAvailable":
                complete.accept(success(available(activity)));
                return;
            case "authenticate":
                if (!(payload.opt("title") instanceof String) || payload.optString("title").trim().isEmpty()
                        || payload.optString("title").indexOf('\0') >= 0) {
                    complete.accept(error("Authentication requires a title"));
                    return;
                }
                if (pending != null) {
                    complete.accept(error("Biometric authentication is already pending"));
                    return;
                }
                if (!available(activity)) {
                    complete.accept(error("Strong biometric authentication is unavailable"));
                    return;
                }
                authenticate(activity, payload, complete);
                return;
            default:
                complete.accept(error("Unknown biometrics operation: " + operation));
        }
    }

    private boolean available(Activity activity) {
        try {
            BiometricManager manager = activity.getSystemService(BiometricManager.class);
            return manager != null
                && manager.canAuthenticate(AUTHENTICATORS) == BiometricManager.BIOMETRIC_SUCCESS;
        } catch (RuntimeException unavailable) {
            return false;
        }
    }

    private void authenticate(Activity activity, JSONObject payload, Consumer<JSONObject> complete) {
        CancellationSignal signal = new CancellationSignal();
        pending = signal;
        completion = complete;
        timeout = () -> finish(signal, error("Biometric authentication timed out"), true);
        try {
            if (!handler.postDelayed(timeout, 60_000)) {
                finish(signal, error("Cannot open biometric authentication"), true);
                return;
            }
            BiometricPrompt prompt = new BiometricPrompt.Builder(activity)
                .setTitle(payload.optString("title", "Authenticate"))
                .setAllowedAuthenticators(AUTHENTICATORS)
                .setNegativeButton("Cancel", activity.getMainExecutor(),
                    (dialog, which) -> finish(signal, success(false), true))
                .build();
            prompt.authenticate(signal, activity.getMainExecutor(),
                new BiometricPrompt.AuthenticationCallback() {
                    @Override
                    public void onAuthenticationSucceeded(BiometricPrompt.AuthenticationResult result) {
                        finish(signal, result == null ? error("Biometric authentication failed") : success(true), false);
                    }

                    @Override
                    public void onAuthenticationError(int code, CharSequence message) {
                        if (code == BiometricPrompt.BIOMETRIC_ERROR_USER_CANCELED
                                || code == BiometricPrompt.BIOMETRIC_ERROR_CANCELED) {
                            finish(signal, success(false), false);
                            return;
                        }
                        finish(signal, error("Biometric authentication failed (" + code + "): " + message), false);
                    }
                });
        } catch (RuntimeException exception) {
            finish(signal, error("Cannot open biometric authentication"), true);
        }
    }

    private void finish(CancellationSignal signal, JSONObject response, boolean cancel) {
        if (signal == null || pending != signal) return;
        Consumer<JSONObject> complete = completion;
        // Cancellation can invoke the provider's callback synchronously.
        completion = null;
        pending = null;
        handler.removeCallbacks(timeout);
        timeout = null;
        if (cancel) {
            try {
                signal.cancel();
            } catch (RuntimeException ignored) {
                // The prompt is already detached; the PHP request must still finish.
            }
        }
        complete.accept(response);
    }

    @Override
    public void onHostStopped() {
        if (pending != null) finish(pending, success(false), true);
    }

    @Override
    public void onHostDestroyed() {
        onHostStopped();
    }

    private static JSONObject success(Object value) {
        return envelope(true, "value", value);
    }

    private static JSONObject error(String message) {
        return envelope(false, "error", message);
    }

    private static JSONObject envelope(boolean ok, String key, Object value) {
        try {
            return new JSONObject().put("ok", ok).put(key, value);
        } catch (JSONException exception) {
            throw new IllegalStateException(exception);
        }
    }
}
