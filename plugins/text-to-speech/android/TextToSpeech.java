package dev.surfacephp.plugins.text_to_speech;

import android.app.Activity;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.speech.tts.TextToSpeech.OnInitListener;
import android.os.Handler;
import android.os.Looper;
import java.util.Locale;

public final class TextToSpeech implements SurfacePlugin {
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
            if ("stop".equals(op)) {
                onHostStopped();
                reply(done, true, null);
            } else if ("isSpeaking".equals(op)) {
                reply(done, engine != null && engine.isSpeaking(), null);
            } else if ("speak".equals(op)) {
                if (!(p.opt("text") instanceof String) || !(p.opt("rate") instanceof Number)
                        || (p.has("language") && !(p.opt("language") instanceof String))) {
                    throw new IllegalArgumentException("Invalid speech arguments");
                }
                String text = p.getString("text"), lang = p.optString("language");
                float rate = (float) p.getDouble("rate");
                if (text.trim().isEmpty() || text.length() > android.speech.tts.TextToSpeech.getMaxSpeechInputLength()
                        || text.indexOf(0) >= 0 || !(rate >= 0.1f && rate <= 4f)
                        || (!lang.isEmpty() && (lang.length() > 47 || !lang.matches("[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*"))))
                    throw new IllegalArgumentException("Invalid speech arguments");
                onHostStopped();
                int current = generation;
                OnInitListener init = status -> ui.post(() -> {
                    if (current != generation || pending == null) return;
                    pending = null;
                    ui.removeCallbacks(timeout);
                    try {
                        if (status != 0) throw new IllegalStateException("TTS engine unavailable");
                        if (!lang.isEmpty() && engine.setLanguage(Locale.forLanguageTag(lang)) < 0)
                            throw new IllegalArgumentException("Language unavailable");
                        if (engine.setSpeechRate(rate) != 0 || engine.speak(text, 0, null, "surface") != 0)
                            throw new IllegalStateException("Speech failed");
                        reply(done, true, null);
                    } catch (RuntimeException e) {
                        onHostStopped();
                        reply(done, null, e.toString());
                    }
                });
                engine = new android.speech.tts.TextToSpeech(a.getApplicationContext(), init);
                pending = done;
                ui.postDelayed(timeout, 15_000);
            } else throw new IllegalArgumentException("Unknown operation");
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }
    private android.speech.tts.TextToSpeech engine;
    private int generation;
    private Consumer<JSONObject> pending;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable timeout = () -> release("Speech initialization timed out");

    private void release(String error) {
        generation++;
        ui.removeCallbacks(timeout);
        Consumer<JSONObject> done = pending;
        pending = null;
        android.speech.tts.TextToSpeech old = engine;
        engine = null;
        if (old != null) {
            try { old.stop(); } catch (RuntimeException ignored) {}
            try { old.shutdown(); } catch (RuntimeException ignored) {}
        }
        if (done != null) reply(done, null, error);
    }

    @Override public void onHostStopped() { release("Speech initialization interrupted"); }
    @Override public void onHostDestroyed() { onHostStopped(); }
}
