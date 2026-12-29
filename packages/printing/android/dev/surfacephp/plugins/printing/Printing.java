package dev.surfacephp.plugins.printing;

import android.app.Activity;
import android.content.pm.PackageManager;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.ParcelFileDescriptor;
import android.print.PageRange;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintDocumentInfo;
import android.print.PrintJob;
import android.print.PrintManager;
import android.util.Base64;
import dev.surfacephp.app.SurfacePlugin;
import java.io.IOException;
import java.io.OutputStream;
import java.util.Map;
import java.util.function.Consumer;
import org.json.JSONObject;

public final class Printing implements SurfacePlugin {
    private Document active;

    private static JSONObject ok(Object value) {
        return new JSONObject(Map.of("ok", true, "value", value));
    }

    private static JSONObject error(String reason) {
        return new JSONObject(Map.of("ok", false, "error", reason));
    }

    private final class Document extends PrintDocumentAdapter {
        final String title;
        final byte[] bytes;
        final Consumer<JSONObject> done;
        PrintJob job;
        volatile boolean failed;

        Document(String title, byte[] bytes, Consumer<JSONObject> done) {
            this.title = title;
            this.bytes = bytes;
            this.done = done;
        }

        @Override public void onLayout(PrintAttributes oldAttrs, PrintAttributes attrs, CancellationSignal signal,
                LayoutResultCallback callback, Bundle extras) {
            if (signal.isCanceled()) { callback.onLayoutCancelled(); return; }
            PrintDocumentInfo info = new PrintDocumentInfo.Builder(title + ".pdf")
                .setContentType(PrintDocumentInfo.CONTENT_TYPE_DOCUMENT)
                .setPageCount(PrintDocumentInfo.PAGE_COUNT_UNKNOWN).build();
            callback.onLayoutFinished(info, false);
        }

        @Override public void onWrite(PageRange[] pages, ParcelFileDescriptor dest, CancellationSignal signal,
                WriteResultCallback callback) {
            new Thread(() -> {
                try (OutputStream out = new ParcelFileDescriptor.AutoCloseOutputStream(dest)) {
                    for (int i = 0; i < bytes.length && !signal.isCanceled(); i += 32768) {
                        out.write(bytes, i, Math.min(bytes.length - i, 32768));
                    }
                } catch (IOException e) {
                    if (signal.isCanceled()) callback.onWriteCancelled();
                    else { failed = true; callback.onWriteFailed("Cannot spool PDF"); }
                    return;
                }
                if (signal.isCanceled()) callback.onWriteCancelled();
                else {
                    failed = false;
                    callback.onWriteFinished(new PageRange[]{PageRange.ALL_PAGES});
                }
            }, "SurfacePDF").start();
        }

        @Override public void onFinish() {
            if (active != this) return;
            active = null;
            try {
                if (failed || job == null || job.isFailed()) done.accept(error("failed"));
                else done.accept(ok(job.isQueued() || job.isStarted() || job.isBlocked() || job.isCompleted()
                    ? "submitted" : "cancelled"));
            } catch (RuntimeException unavailable) {
                done.accept(error("unavailable"));
            }
        }
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        PrintManager manager = activity.getSystemService(PrintManager.class);
        boolean enabled = manager != null && activity.getPackageManager().hasSystemFeature(PackageManager.FEATURE_PRINTING);
        if ("available".equals(op)) { done.accept(ok(enabled)); return; }
        if (!"pdf".equals(op)) { done.accept(error("invalid")); return; }
        if (!enabled || activity.isFinishing()) { done.accept(error("unavailable")); return; }
        if (active != null) { done.accept(error("busy")); return; }
        String title = args.optString("title", ""), encoded = args.optString("pdf", "");
        if (title.trim().isEmpty() || title.length() > 128 || encoded.length() > 11184812) {
            done.accept(error("invalid")); return;
        }
        try {
            byte[] data = Base64.decode(encoded, Base64.NO_WRAP);
            if (data.length < 8 || data.length > 8388608 || data[0] != '%' || data[1] != 'P'
                    || data[2] != 'D' || data[3] != 'F' || data[4] != '-') {
                done.accept(error("invalid")); return;
            }
            Document document = active = new Document(title, data, done);
            document.job = manager.print(title, document, null);
            if (document.job == null) document.onFinish();
        } catch (RuntimeException failure) {
            active = null;
            done.accept(error("unavailable"));
        }
    }

    @Override public void onHostDestroyed() {
        if (active != null) active.done.accept(ok("cancelled"));
        active = null;
    }
}
