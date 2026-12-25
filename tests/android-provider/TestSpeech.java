package dev.surfacephp.fixture;

import android.content.ContextParams;
import android.content.Intent;
import android.os.Bundle;
import android.os.RemoteException;
import android.speech.RecognitionService;
import android.speech.RecognizerIntent;
import android.speech.SpeechRecognizer;
import android.util.Log;
import java.util.ArrayList;
import java.util.Collections;

/** Deterministic framework callback source, never records audio. */
public final class TestSpeech extends RecognitionService {
    @Override protected void onStartListening(Intent request, Callback listener) {
        try {
            // Attribute the test session to the caller, as required of a service
            // that handles its own input on API 35. No microphone is opened.
            createContext(new ContextParams.Builder().setNextAttributionSource(
                listener.getCallingAttributionSource()).build());
            listener.readyForSpeech(new Bundle());
            listener.beginningOfSpeech();
            listener.partialResults(result("Partial"));
            if ("en-CA".equals(request.getStringExtra(RecognizerIntent.EXTRA_LANGUAGE))) {
                Log.i("SurfaceFixture", "Recognition pending");
                return;
            }
            listener.endOfSpeech();
            listener.results(result("Transcribed"));
        } catch (RemoteException e) {
            throw new IllegalStateException(e);
        }
    }

    private Bundle result(String text) {
        Bundle result = new Bundle();
        result.putStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION,
            new ArrayList<>(Collections.singletonList(text)));
        return result;
    }

    @Override protected void onCancel(Callback listener) {
        Log.i("SurfaceFixture", "Recognition cancelled");
    }
    @Override protected void onStopListening(Callback listener) {
        try {
            listener.endOfSpeech();
            listener.results(result("Stopped"));
            Log.i("SurfaceFixture", "Recognition stopped");
        } catch (RemoteException e) {
            throw new IllegalStateException(e);
        }
    }
}
