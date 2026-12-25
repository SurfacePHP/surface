package dev.surfacephp.plugins.secure_storage;

import android.app.Activity;
import android.content.Context;
import android.content.SharedPreferences;
import android.os.Handler;
import android.os.Looper;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;
import dev.surfacephp.app.SurfacePlugin;
import java.nio.charset.StandardCharsets;
import java.security.KeyStore;
import java.security.MessageDigest;
import java.util.HashSet;
import java.util.Set;
import java.util.concurrent.ArrayBlockingQueue;
import java.util.concurrent.ThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import java.util.function.Consumer;
import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;
import org.json.JSONObject;

public final class SecureStorage implements SurfacePlugin {
    private static final String ALIAS = "dev.surfacephp.secure_storage.v1";
    private static final String UNAVAILABLE = "Secure storage unavailable or encrypted data cannot be accessed";
    // Preserve provider ordering across activity recreation. A stalled system
    // service must not create additional workers or an unbounded write queue.
    private static final ThreadPoolExecutor WORKER = new ThreadPoolExecutor(
        1, 1, 20, TimeUnit.SECONDS, new ArrayBlockingQueue<>(128), action -> {
            Thread thread = new Thread(action, "SurfaceSecureStorage");
            thread.setDaemon(true);
            return thread;
        });
    static { WORKER.allowCoreThreadTimeOut(true); }
    private final Handler handler = new Handler(Looper.getMainLooper());
    private final Set<Job> pending = new HashSet<>();
    private boolean closed;

    private static SecretKey key(boolean create) throws Exception {
        KeyStore store = KeyStore.getInstance("AndroidKeyStore");
        store.load(null);
        if (store.containsAlias(ALIAS)) return (SecretKey) store.getKey(ALIAS, null);
        if (!create) throw new IllegalStateException("Encryption key unavailable");
        KeyGenerator generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore");
        generator.init(new KeyGenParameterSpec.Builder(ALIAS,
            KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
            .setKeySize(256)
            .build());
        return generator.generateKey();
    }

    private static byte[] bytes(String value) {
        return value.getBytes(StandardCharsets.UTF_8);
    }

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        Object input = payload.opt("key");
        Object plaintext = payload.opt("value");
        if (!(input instanceof String) || ((String) input).isEmpty() || ((String) input).length() > 256
                || (!"get".equals(operation) && !"set".equals(operation) && !"delete".equals(operation))
                || ("set".equals(operation) && (!(plaintext instanceof String) || ((String) plaintext).length() > 65536))) {
            complete.accept(error("Invalid secure storage operation or input"));
            return;
        }
        if (closed) {
            complete.accept(error("Secure storage host closed"));
            return;
        }
        Job job = new Job(complete);
        synchronized (pending) { pending.add(job); }
        try {
            Context context = activity.getApplicationContext();
            if (context == null || !handler.postDelayed(job.timeout, 30_000)) {
                job.finish(error(UNAVAILABLE));
                return;
            }
            job.work = () -> job.perform(context, operation, (String) input,
                "set".equals(operation) ? (String) plaintext : null);
            WORKER.execute(job.work);
        } catch (RuntimeException rejected) {
            job.finish(error(UNAVAILABLE));
        }
    }

    @Override public void onHostDestroyed() {
        closed = true;
        Job[] jobs;
        synchronized (pending) { jobs = pending.toArray(new Job[0]); }
        for (Job job : jobs) job.finish(error("Secure storage host closed"));
    }

    private static JSONObject error(String message) {
        try {
            return new JSONObject().put("ok", false).put("error", message);
        } catch (org.json.JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    private final class Job {
        private volatile Consumer<JSONObject> completion;
        private Runnable work;
        private final Runnable timeout = () -> finish(error("Secure storage request timed out"));

        Job(Consumer<JSONObject> completion) { this.completion = completion; }

        void finish(JSONObject result) {
            Consumer<JSONObject> callback;
            synchronized (pending) {
                if (!pending.remove(this)) return;
                callback = completion;
                completion = null;
            }
            handler.removeCallbacks(timeout);
            if (work != null) WORKER.remove(work);
            callback.accept(result);
        }

        void perform(Context context, String operation, String name, String plaintext) {
            if (completion == null) return;
            JSONObject result;
            try {
                String entry = Base64.encodeToString(
                    MessageDigest.getInstance("SHA-256").digest(bytes(name)), Base64.NO_WRAP);
                SharedPreferences prefs = context.getSharedPreferences("surface_secure_storage", Context.MODE_PRIVATE);
                if (completion == null) return;
                Object value;
                switch (operation) {
                    case "set": {
                        Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
                        cipher.init(Cipher.ENCRYPT_MODE, key(true));
                        cipher.updateAAD(bytes(name));
                        String encrypted = Base64.encodeToString(cipher.getIV(), Base64.NO_WRAP) + ":"
                            + Base64.encodeToString(cipher.doFinal(bytes(plaintext)), Base64.NO_WRAP);
                        SharedPreferences.Editor editor = prefs.edit().putString(entry, encrypted);
                        if (completion == null) return;
                        if (!editor.commit()) throw new IllegalStateException();
                        value = true;
                        break;
                    }
                    case "get": {
                        String stored = prefs.getString(entry, null);
                        if (stored == null) {
                            value = JSONObject.NULL;
                            break;
                        }
                        String[] parts = stored.split(":", -1);
                        if (parts.length != 2) throw new IllegalStateException();
                        Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
                        cipher.init(Cipher.DECRYPT_MODE, key(false),
                            new GCMParameterSpec(128, Base64.decode(parts[0], Base64.NO_WRAP)));
                        cipher.updateAAD(bytes(name));
                        value = new String(cipher.doFinal(Base64.decode(parts[1], Base64.NO_WRAP)), StandardCharsets.UTF_8);
                        break;
                    }
                    case "delete": {
                        SharedPreferences.Editor editor = prefs.edit().remove(entry);
                        if (completion == null) return;
                        if (!editor.commit()) throw new IllegalStateException();
                        value = true;
                        break;
                    }
                    default:
                        throw new IllegalArgumentException();
                }
                result = new JSONObject().put("ok", true).put("value", value);
            } catch (Exception failure) {
                // Never return provider exception details or input values.
                result = error(UNAVAILABLE);
            }
            finish(result);
        }
    }
}
