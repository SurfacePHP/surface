package dev.surfacephp.fixture;

import android.speech.tts.SynthesisCallback;
import android.speech.tts.SynthesisRequest;
import android.speech.tts.TextToSpeech;
import android.speech.tts.TextToSpeechService;
import android.util.Log;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;

/** Holds a framework request until cancellation. No synthesis or audio data. */
public final class SilentEngine extends TextToSpeechService {
    private volatile CountDownLatch pending;

    @Override protected String[] onGetLanguage() {
        return new String[]{"eng", "USA", ""};
    }

    @Override protected int onIsLanguageAvailable(String lang, String country, String variant) {
        if ("fra".equals(lang)) Log.i("SurfaceFixture", "Unsupported language requested");
        return "eng".equals(lang) ? TextToSpeech.LANG_COUNTRY_AVAILABLE : TextToSpeech.LANG_NOT_SUPPORTED;
    }

    @Override protected int onLoadLanguage(String lang, String country, String variant) {
        return onIsLanguageAvailable(lang, country, variant);
    }

    @Override protected void onStop() {
        CountDownLatch current = pending;
        if (current != null) {
            Log.i("SurfaceFixture", "Speech stopped");
            current.countDown();
        }
    }

    @Override protected void onSynthesizeText(SynthesisRequest request, SynthesisCallback callback) {
        CountDownLatch current = new CountDownLatch(1);
        pending = current;
        try {
            if ("Fixture".contentEquals(request.getCharSequenceText()) && request.getSpeechRate() == 120
                    && "eng".equals(request.getLanguage())) {
                Log.i("SurfaceFixture", "Speech held");
                current.await(35, TimeUnit.SECONDS);
            } else {
                Log.e("SurfaceFixture", "Unexpected request: " + request.getSpeechRate() + " " + request.getLanguage());
            }
        } catch (InterruptedException interrupted) {
            Thread.currentThread().interrupt();
        } finally {
            pending = null;
            callback.error();
        }
    }
}
