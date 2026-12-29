package dev.surfacephp.plugins.recorder;

import android.Manifest;
import android.app.Activity;
import android.content.pm.PackageManager;
import android.media.MediaRecorder;
import dev.surfacephp.app.SurfacePlugin;
import java.io.File;
import java.io.IOException;
import java.util.Map;
import java.util.function.Consumer;
import org.json.JSONObject;

public final class Recorder implements SurfacePlugin {
    private static final int REQUEST = 0x6a81;
    private static final String MIC = Manifest.permission.RECORD_AUDIO;
    private Consumer<JSONObject> permission;
    private MediaRecorder recorder;
    private File file;
    private boolean paused;

    private static JSONObject ok(Object value) {
        return new JSONObject(Map.of("ok", true, "value", value));
    }

    private static JSONObject error(String reason) {
        return new JSONObject(Map.of("ok", false, "error", reason));
    }

    private void release(boolean discard) {
        MediaRecorder current = recorder;
        recorder = null;
        paused = false;
        if (current != null) {
            try { current.release(); } catch (RuntimeException ignored) {}
        }
        if (discard && file != null) file.delete();
        file = null;
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        boolean granted = activity.checkSelfPermission(MIC) == PackageManager.PERMISSION_GRANTED;
        if ("status".equals(op)) {
            done.accept(ok(Map.of("state", recorder == null ? "idle" : paused ? "paused" : "recording",
                "granted", granted)));
            return;
        }
        if ("permission".equals(op)) {
            if (granted) { done.accept(ok(true)); return; }
            if (permission != null) { done.accept(error("busy")); return; }
            permission = done;
            try { activity.requestPermissions(new String[]{MIC}, REQUEST); }
            catch (RuntimeException failure) { permission = null; done.accept(error("unavailable")); }
            return;
        }
        if ("cancel".equals(op)) {
            boolean active = recorder != null;
            release(true);
            done.accept(ok(active));
            return;
        }
        JSONObject result;
        try {
            switch (op) {
                case "start":
                    if (recorder != null || permission != null) { done.accept(error("busy")); return; }
                    if (!granted) { done.accept(error("denied")); return; }
                    if (!activity.hasWindowFocus() || activity.isFinishing()) { done.accept(error("inactive")); return; }
                    file = File.createTempFile("recording-", ".m4a", activity.getFilesDir());
                    recorder = new MediaRecorder(activity);
                    recorder.setOnErrorListener((source, what, extra) -> {
                        if (source == recorder) release(true);
                    });
                    recorder.setAudioSource(MediaRecorder.AudioSource.MIC);
                    recorder.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4);
                    recorder.setAudioEncoder(MediaRecorder.AudioEncoder.AAC);
                    recorder.setAudioChannels(1);
                    recorder.setAudioSamplingRate(44100);
                    recorder.setAudioEncodingBitRate(96000);
                    recorder.setOutputFile(file);
                    recorder.prepare();
                    recorder.start();
                    result = ok(true);
                    break;
                case "pause":
                    if (recorder == null || paused) { done.accept(error("invalid-state")); return; }
                    recorder.pause();
                    paused = true;
                    result = ok(true);
                    break;
                case "resume":
                    if (recorder == null || !paused) { done.accept(error("invalid-state")); return; }
                    recorder.resume();
                    paused = false;
                    result = ok(true);
                    break;
                case "stop":
                    if (recorder == null) { done.accept(error("invalid-state")); return; }
                    recorder.stop();
                    if (file.length() == 0) throw new IOException("empty");
                    result = ok(file.getAbsolutePath());
                    release(false);
                    break;
                default:
                    result = error("invalid");
            }
        } catch (IOException | RuntimeException failure) {
            release(true);
            result = error("unavailable");
        }
        done.accept(result);
    }

    @Override public void onRequestPermissionsResult(int code, String[] names, int[] grants) {
        if (code != REQUEST || permission == null) return;
        Consumer<JSONObject> done = permission;
        permission = null;
        done.accept(ok(names.length == 1 && MIC.equals(names[0]) && grants.length == 1
            && grants[0] == PackageManager.PERMISSION_GRANTED));
    }

    @Override public void onHostStopped() { release(true); }
    @Override public void onHostDestroyed() {
        release(true);
        if (permission != null) permission.accept(error("cancelled"));
        permission = null;
    }
}
