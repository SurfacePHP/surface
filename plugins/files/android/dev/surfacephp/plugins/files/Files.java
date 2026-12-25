package dev.surfacephp.plugins.files;

import android.app.Activity;
import android.content.ClipData;
import android.content.ContentResolver;
import android.content.Intent;
import android.content.res.AssetFileDescriptor;
import android.database.Cursor;
import android.net.Uri;
import android.os.CancellationSignal;
import android.os.Handler;
import android.os.Looper;
import android.provider.OpenableColumns;
import android.util.Base64;
import dev.surfacephp.app.SurfacePlugin;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.util.ArrayList;
import java.util.UUID;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.util.concurrent.atomic.AtomicReference;
import java.util.function.Consumer;
import org.json.JSONObject;
import org.json.JSONException;
import org.json.JSONArray;

public final class Files implements SurfacePlugin {
    private static int serial;
    private int pickerCode;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable pickerTimeout = () -> finishPicker(error("Document picker timed out"));
    private static final int MAX_BYTES = 1024 * 1024;
    private Consumer<JSONObject> pending;
    private ContentResolver resolver;
    private boolean streaming;
    private int multipleLimit;
    private final ExecutorService worker = Executors.newSingleThreadExecutor();
    private Document document;
    private Job running;

    private static void close(InputStream input) {
        if (input != null) {
            try { input.close(); } catch (Exception ignored) {}
        }
    }

    private static final class Document {
        final String id = UUID.randomUUID().toString();
        final InputStream stream;
        final Long size;
        long position;

        Document(InputStream stream, Long size) {
            this.stream = stream;
            this.size = size;
        }
    }

    /** Exactly one provider operation owns the descriptor while the worker is active. */
    private final class Job {
        final Consumer<JSONObject> complete;
        final CancellationSignal signal = new CancellationSignal();
        final AtomicReference<InputStream> input = new AtomicReference<>();
        final Runnable timeout = () -> abort("Document operation timed out");
        Future<?> future;

        Job(Consumer<JSONObject> complete) {
            this.complete = complete;
            running = this;
            ui.postDelayed(timeout, 30_000);
        }

        InputStream open(ContentResolver content, Uri uri) throws Exception {
            AssetFileDescriptor descriptor = content.openAssetFileDescriptor(uri, "r", signal);
            if (descriptor == null) throw new IllegalStateException();
            InputStream stream;
            try {
                stream = descriptor.createInputStream();
            } catch (Exception failure) {
                descriptor.close();
                throw failure;
            }
            input.set(stream);
            if (signal.isCanceled()) {
                close(input.getAndSet(null));
                throw new InterruptedException();
            }
            return stream;
        }

        void finish(JSONObject result, Document keep) {
            ui.post(() -> {
                if (running != this) return;
                ui.removeCallbacks(timeout);
                running = null;
                if (keep != null) {
                    document = keep;
                    input.set(null);
                } else {
                    close(input.getAndSet(null));
                }
                complete.accept(result);
            });
        }

        void abort(String message) {
            if (running != this) return;
            running = null;
            ui.removeCallbacks(timeout);
            try { signal.cancel(); } catch (RuntimeException ignored) {}
            close(input.getAndSet(null));
            if (future != null) future.cancel(true);
            complete.accept(error(message));
        }
    }

    private static JSONObject success(Object value) {
        try {
            return new JSONObject().put("ok", true).put("value", value);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    private static JSONObject error(String message) {
        try {
            return new JSONObject().put("ok", false).put("error", message);
        } catch (JSONException impossible) {
            throw new IllegalStateException(impossible);
        }
    }

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        if (worker.isShutdown() || running != null || pending != null) {
            complete.accept(error(worker.isShutdown() ? "Document host destroyed"
                : pending != null ? "A document picker is already open" : "Document operation in progress"));
            return;
        }
        if (operation.equals("read") || operation.equals("close")) {
            Document current = document;
            if (current == null || !current.id.equals(payload.opt("id"))) {
                complete.accept(error("Document stream is closed or unknown"));
                return;
            }
            document = null;
            Job job = new Job(complete);
            job.input.set(current.stream);
            job.future = worker.submit(() -> streamOperation(operation, current, job));
            return;
        }
        boolean multiple = operation.equals("pickMany");
        if (!operation.equals("pick") && !operation.equals("open") && !multiple) {
            complete.accept(error("Unknown operation"));
            return;
        }
        Object mime = payload.opt("mimeType");
        if (!(mime instanceof String) || !((String) mime).matches("(\\*/\\*|[A-Za-z0-9.+_-]+/(\\*|[A-Za-z0-9.+_-]+))")) {
            complete.accept(error("Invalid MIME type"));
            return;
        }
        Object limit = payload.opt("limit");
        if (multiple && (!(limit instanceof Integer) || (int) limit < 1 || (int) limit > 16)) {
            complete.accept(error("Invalid document limit"));
            return;
        }
        Intent intent = new Intent(Intent.ACTION_OPEN_DOCUMENT)
            .addCategory(Intent.CATEGORY_OPENABLE)
            .setType((String) mime)
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        pending = complete;
        streaming = operation.equals("open");
        multipleLimit = multiple ? (int) limit : 0;
        if (multiple) intent.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true);
        try {
            resolver = activity.getContentResolver();
            pickerCode = 0x7d00 | (++serial & 0xff);
            ui.postDelayed(pickerTimeout, 240_000);
            activity.startActivityForResult(intent, pickerCode);
        } catch (RuntimeException failure) {
            finishPicker(error("Cannot launch document picker"));
        }
    }

    private void finishPicker(JSONObject result) {
        if (pending == null) return;
        ui.removeCallbacks(pickerTimeout);
        Consumer<JSONObject> callback = pending;
        pending = null;
        resolver = null;
        callback.accept(result);
    }

    @Override
    public void onActivityResult(int requestCode, int resultCode, Intent data) {
        if (requestCode != pickerCode || pending == null) return;
        ui.removeCallbacks(pickerTimeout);
        Consumer<JSONObject> complete = pending;
        ContentResolver content = resolver;
        boolean openStream = streaming;
        int limit = multipleLimit;
        pending = null;
        resolver = null;
        if (resultCode == Activity.RESULT_CANCELED) {
            complete.accept(success(JSONObject.NULL));
            return;
        }
        if (resultCode != Activity.RESULT_OK || data == null) {
            complete.accept(error("No readable document returned"));
            return;
        }
        ArrayList<Uri> selected = new ArrayList<>();
        ClipData clip = data.getClipData();
        if (limit > 0 && clip != null) {
            if (clip.getItemCount() > limit) {
                complete.accept(error("Too many documents selected"));
                return;
            }
            for (int i = 0; i < clip.getItemCount(); i++) selected.add(clip.getItemAt(i).getUri());
        } else {
            selected.add(data.getData());
        }
        if (selected.isEmpty() || selected.stream().anyMatch(uri -> uri == null || !"content".equals(uri.getScheme()))) {
            complete.accept(error("No readable document returned"));
            return;
        }
        Job job = new Job(complete);
        if (openStream && document != null) {
            close(document.stream);
            document = null;
        }
        job.future = worker.submit(() -> {
            if (openStream) {
                openDocument(content, selected.get(0), job);
                return;
            }
            JSONObject result;
            try {
                JSONArray files = new JSONArray();
                int remaining = MAX_BYTES;
                for (Uri uri : selected) {
                    try (ByteArrayOutputStream output = new ByteArrayOutputStream()) {
                        InputStream input = job.open(content, uri);
                        byte[] buffer = new byte[8192];
                        int count;
                        while ((count = input.read(buffer)) != -1) {
                            if (count == 0 || job.signal.isCanceled()) throw new IllegalStateException();
                            remaining -= count;
                            if (remaining < 0) throw new TooLarge();
                            output.write(buffer, 0, count);
                        }
                        String mimeType = content.getType(uri);
                        files.put(new JSONObject()
                            .put("mimeType", mimeType == null ? JSONObject.NULL : mimeType)
                            .put("size", output.size())
                            .put("base64", Base64.encodeToString(output.toByteArray(), Base64.NO_WRAP)));
                    } finally {
                        close(job.input.getAndSet(null));
                    }
                }
                result = success(limit > 0 ? files : files.get(0));
            } catch (TooLarge overflow) {
                result = error(limit > 0 ? "Selected documents exceed the 1 MiB limit"
                                         : "Selected document exceeds the 1 MiB limit");
            } catch (Exception failure) {
                result = error("Cannot read selected document");
            }
            job.finish(result, null);
        });
    }

    private static final class TooLarge extends Exception {}

    @Override public void onHostDestroyed() {
        if (worker.isShutdown()) return;
        worker.shutdownNow();
        finishPicker(error("Document host destroyed"));
        if (running != null) running.abort("Document host destroyed");
        if (document != null) close(document.stream);
        document = null;
    }

    private void openDocument(ContentResolver content, Uri uri, Job job) {
        try {
            String name = null;
            Long size = null;
            try (Cursor cursor = content.query(uri, new String[]{
                    OpenableColumns.DISPLAY_NAME, OpenableColumns.SIZE}, null, null, null, job.signal)) {
                if (cursor != null && cursor.moveToFirst()) {
                    int nameColumn = cursor.getColumnIndex(OpenableColumns.DISPLAY_NAME);
                    int sizeColumn = cursor.getColumnIndex(OpenableColumns.SIZE);
                    if (nameColumn >= 0) name = cursor.getString(nameColumn);
                    if (sizeColumn >= 0 && !cursor.isNull(sizeColumn) && cursor.getLong(sizeColumn) >= 0)
                        size = cursor.getLong(sizeColumn);
                }
            }
            Document current = new Document(job.open(content, uri), size);
            String mimeType = content.getType(uri);
            job.finish(success(new JSONObject()
                .put("id", current.id)
                .put("name", name == null ? JSONObject.NULL : name)
                .put("size", size == null ? JSONObject.NULL : size)
                .put("mimeType", mimeType == null ? JSONObject.NULL : mimeType)), current);
        } catch (Exception failure) {
            job.finish(error("Cannot open selected document"), null);
        }
    }

    private void streamOperation(String operation, Document current, Job job) {
        if (operation.equals("close")) {
            close(job.input.getAndSet(null));
            job.finish(success(true), null);
            return;
        }
        try {
            byte[] buffer = new byte[64 * 1024];
            int count = current.stream.read(buffer);
            if (count == 0 || (current.size != null && (count < 0 ? current.size != current.position
                    : count > current.size - current.position))) throw new IllegalStateException();
            if (count > 0) current.position += count;
            job.finish(success(new JSONObject()
                .put("base64", count < 0 ? "" : Base64.encodeToString(buffer, 0, count, Base64.NO_WRAP))
                .put("eof", count < 0)), current);
        } catch (Exception failure) {
            job.finish(error("Cannot read document stream"), null);
        }
    }
}
