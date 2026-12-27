package dev.surfacephp.fixture;

import android.content.ComponentName;
import android.content.Context;
import android.content.ContextParams;
import android.content.Intent;
import android.content.ServiceConnection;
import android.os.Bundle;
import android.os.Handler;
import android.os.IBinder;
import android.os.RemoteException;
import android.speech.RecognitionService;
import android.speech.RecognizerIntent;
import android.speech.SpeechRecognizer;
import android.util.Log;
import java.util.ArrayList;
import java.util.Collections;

/** Deterministic framework callback source, never records audio. */
public final class TestSpeech extends RecognitionService {
    // Android can unbind the last recognizer immediately after cancel(). Keep
    // the fixture alive until its main thread actually receives the callback.
    // Never complete a request or simulate cancellation on a timeout.
    private ServiceConnection pending;

    private void hold() {
        Context app = getApplicationContext();
        ServiceConnection connection = new ServiceConnection() {
            @Override public void onServiceConnected(ComponentName name, IBinder service) {}
            @Override public void onServiceDisconnected(ComponentName name) {}
        };
        if (pending != null || !app.bindService(new Intent(app, TestSpeech.class), connection,
                Context.BIND_AUTO_CREATE)) {
            throw new IllegalStateException("Speech fixture binding failed");
        }
        pending = connection;
        new Handler(getMainLooper()).postDelayed(() -> {
            if (pending == connection) {
                Log.e("SurfaceFixture", "Recognition callback timeout");
                release();
            }
        }, 30000);
    }

    private void release() {
        if (pending != null) {
            getApplicationContext().unbindService(pending);
            pending = null;
        }
    }

    @Override protected void onStartListening(Intent request, Callback listener) {
        try {
            // Attribute the test session to the caller, as required of a service
            // that handles its own input on API 35. No microphone is opened.
            createContext(new ContextParams.Builder().setNextAttributionSource(
                listener.getCallingAttributionSource()).build());
            boolean wait = "en-CA".equals(request.getStringExtra(RecognizerIntent.EXTRA_LANGUAGE));
            if (wait) hold();
            listener.readyForSpeech(new Bundle());
            listener.beginningOfSpeech();
            listener.partialResults(result("Partial"));
            if (wait) {
                Log.i("SurfaceFixture", "Recognition pending");
                return;
            }
            listener.endOfSpeech();
            listener.results(result("Transcribed"));
        } catch (RemoteException e) {
            release();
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
        release();
    }
    @Override protected void onStopListening(Callback listener) {
        try {
            listener.endOfSpeech();
            listener.results(result("Stopped"));
            Log.i("SurfaceFixture", "Recognition stopped");
        } catch (RemoteException e) {
            throw new IllegalStateException(e);
        } finally {
            release();
        }
    }
}
