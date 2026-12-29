package dev.surfacephp.plugins.crop;

import android.app.Activity;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.Matrix;
import android.media.ExifInterface;
import android.util.Base64;
import dev.surfacephp.app.SurfacePlugin;
import java.io.ByteArrayInputStream;
import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.util.Map;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.function.Consumer;
import org.json.JSONObject;

public final class Cropper implements SurfacePlugin {
    private final AtomicBoolean busy = new AtomicBoolean();

    private static JSONObject error(String reason) {
        return new JSONObject(Map.of("ok", false, "error", reason));
    }

    private static JSONObject crop(JSONObject args) throws IOException {
        String encoded = args.optString("image", "");
        int x = args.optInt("x", -1), y = args.optInt("y", -1);
        int w = args.optInt("width"), h = args.optInt("height");
        if (encoded.length() > 5592408 || x < 0 || y < 0 || w < 1 || h < 1 || (long)w * h > 1048576) {
            return error("invalid");
        }
        byte[] source = Base64.decode(encoded, Base64.NO_WRAP);
        if (source.length > 4194304) return error("invalid");
        BitmapFactory.Options bounds = new BitmapFactory.Options();
        bounds.inJustDecodeBounds = true;
        BitmapFactory.decodeByteArray(source, 0, source.length, bounds);
        if (!("image/jpeg".equals(bounds.outMimeType) || "image/png".equals(bounds.outMimeType))
                || bounds.outWidth <= 0 || bounds.outHeight <= 0 || bounds.outWidth > 8192 || bounds.outHeight > 8192
                || bounds.outWidth * bounds.outHeight > 8388608) return error("invalid");
        ExifInterface exif = new ExifInterface(new ByteArrayInputStream(source));
        int orientation = exif.getAttributeInt(ExifInterface.TAG_ORIENTATION, 1);
        Matrix transform = new Matrix();
        switch (orientation) {
            case 2: transform.setScale(-1, 1); break;
            case 3: transform.setRotate(180); break;
            case 4: transform.setScale(1, -1); break;
            case 5: transform.setRotate(90); transform.postScale(-1, 1); break;
            case 6: transform.setRotate(90); break;
            case 7: transform.setRotate(-90); transform.postScale(-1, 1); break;
            case 8: transform.setRotate(-90); break;
        }
        Bitmap raw = BitmapFactory.decodeByteArray(source, 0, source.length);
        if (raw == null) return error("invalid");
        Bitmap upright = null, part = null;
        try {
            upright = Bitmap.createBitmap(raw, 0, 0, raw.getWidth(), raw.getHeight(), transform, false);
            if (x > upright.getWidth() - w || y > upright.getHeight() - h) return error("bounds");
            part = Bitmap.createBitmap(upright, x, y, w, h);
            ByteArrayOutputStream out = new ByteArrayOutputStream();
            if (!part.compress(Bitmap.CompressFormat.PNG, 100, out)) return error("failed");
            return new JSONObject(Map.of("ok", true, "value", Base64.encodeToString(out.toByteArray(), Base64.NO_WRAP)));
        } finally {
            if (part != null && part != upright) part.recycle();
            if (upright != null && upright != raw) upright.recycle();
            raw.recycle();
        }
    }

    @Override public void call(Activity activity, String op, JSONObject args, Consumer<JSONObject> done) {
        if (!"crop".equals(op)) { done.accept(error("invalid")); return; }
        if (!busy.compareAndSet(false, true)) { done.accept(error("busy")); return; }
        new Thread(() -> {
            JSONObject result;
            try { result = crop(args); }
            catch (IOException | RuntimeException failure) { result = error("invalid"); }
            catch (OutOfMemoryError failure) { result = error("unavailable"); }
            finally { busy.set(false); }
            done.accept(result);
        }, "SurfaceCrop").start();
    }
}
