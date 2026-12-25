package dev.surfacephp.plugins.native_maps;

import android.app.Activity;
import android.app.Dialog;
import android.graphics.*;
import android.util.LruCache;
import android.view.*;
import android.widget.*;
import java.io.*;
import java.net.*;
import java.util.*;
import java.util.concurrent.*;

/** Web Mercator viewport. Only visible tiles are requested. */
final class MapView extends View {
    private final double markerX, markerY;
    private double x, y;
    private int zoom;
    private final int tile;
    private final Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG | Paint.FILTER_BITMAP_FLAG);
    private final LruCache<String, Bitmap> images = new LruCache<>(64);
    private final Set<String> pending = new HashSet<>();
    private final Set<String> failed = new HashSet<>();
    private final ExecutorService workers = Executors.newFixedThreadPool(2);
    private final GestureDetector gesture;
    private final TextView status;
    private boolean stopped;
    private final File cache;
    private final String agent;

    MapView(Activity host, double lat, double lon, int level) {
        super(host);
        zoom = level;
        x = markerX = (lon + 180) / 360;
        y = markerY = .5 - Math.log(Math.tan(Math.PI / 4 + Math.toRadians(lat) / 2)) / (2 * Math.PI);
        tile = Math.round(256 * getResources().getDisplayMetrics().density);
        cache = new File(host.getCacheDir(), "surface-map");
        agent = host.getPackageName() + "/1 SurfacePHP-NativeMaps/0.1";
        status = new TextView(host);
        setContentDescription(lat + ", " + lon);
        setBackgroundColor(0xffe3e8ed);
        gesture = new GestureDetector(host, new GestureDetector.SimpleOnGestureListener() {
            @Override public boolean onDown(MotionEvent e) { return true; }
            @Override public boolean onDoubleTap(MotionEvent e) { scale(1); return true; }
            @Override public boolean onScroll(MotionEvent start, MotionEvent end, float dx, float dy) {
                double world = (double)tile * (1 << zoom);
                x += dx / world;
                x -= Math.floor(x);
                y = Math.max(0, Math.min(1, y + dy / world));
                invalidate();
                return true;
            }
        });
    }

    private void scale(int delta) {
        zoom = Math.min(19, Math.max(2, zoom + delta));
        invalidate();
    }

    @Override public boolean onTouchEvent(MotionEvent event) { return gesture.onTouchEvent(event); }

    Dialog dialog(Activity host, String label) {
        Dialog dialog = new Dialog(host, android.R.style.Theme_DeviceDefault_NoActionBar);
        LinearLayout layout = new LinearLayout(host);
        layout.setOrientation(LinearLayout.VERTICAL);
        layout.setFitsSystemWindows(true);
        TextView title = new TextView(host);
        title.setText(label.isEmpty() ? getContentDescription() : label);
        title.setMaxLines(2);
        title.setTextSize(19);
        title.setGravity(Gravity.CENTER);
        layout.addView(title);
        layout.addView(this, new LinearLayout.LayoutParams(-1, 0, 1));
        status.setGravity(Gravity.CENTER);
        status.setOnClickListener(v -> { failed.clear(); invalidate(); });
        layout.addView(status);
        LinearLayout bar = new LinearLayout(host);
        for (String action : new String[]{"−", "+", "Center", host.getString(android.R.string.cancel)}) {
            Button button = new Button(host);
            button.setText(action);
            button.setOnClickListener(v -> {
                if ("−".equals(action)) scale(-1);
                else if ("+".equals(action)) scale(1);
                else if ("Center".equals(action)) { x = markerX; y = markerY; invalidate(); }
                else dialog.dismiss();
            });
            bar.addView(button, new LinearLayout.LayoutParams(0, -2, 1));
        }
        layout.addView(bar);
        dialog.setContentView(layout);
        return dialog;
    }

    @Override protected void onDraw(Canvas canvas) {
        int n = 1 << zoom;
        double left = x * n - getWidth() / (2.0 * tile);
        double top = y * n - getHeight() / (2.0 * tile);
        boolean missing = false, loading = false;
        for (int i = (int)Math.floor(left); i < left + (double)getWidth() / tile; i++) {
            for (int j = Math.max(0, (int)Math.floor(top)); j < Math.min(n, top + (double)getHeight() / tile); j++) {
                String key = zoom + "/" + Math.floorMod(i, n) + "/" + j;
                Bitmap image = images.get(key);
                if (image == null) {
                    if (failed.contains(key)) missing = true;
                    else { loading = true; request(key); }
                    continue;
                }
                int l = (int)Math.round((i - left) * tile), t = (int)Math.round((j - top) * tile);
                canvas.drawBitmap(image, null, new Rect(l, t, l + tile, t + tile), paint);
            }
        }
        double dx = markerX - x;
        float mx = (float)(getWidth() / 2.0 + (dx - Math.rint(dx)) * n * tile);
        float my = (float)(getHeight() / 2.0 + (markerY - y) * n * tile);
        paint.setColor(Color.WHITE);
        canvas.drawCircle(mx, my, tile / 22f, paint);
        paint.setColor(0xffda2438);
        canvas.drawCircle(mx, my, tile / 30f, paint);
        String info = "© OpenStreetMap contributors · z" + zoom
            + (missing ? "\nTiles unavailable · tap to retry" : loading ? "\nLoading…" : "");
        if (!info.contentEquals(status.getText())) status.setText(info);
    }

    private void request(String key) {
        if (stopped || pending.size() >= 16 || !pending.add(key)) return;
        workers.execute(() -> {
            Bitmap image = null;
            try { image = load(key); } catch (IOException | RuntimeException ignored) {}
            Bitmap result = image;
            post(() -> {
                if (stopped) return;
                pending.remove(key);
                if (result == null) failed.add(key);
                else images.put(key, result);
                invalidate();
            });
        });
    }

    private Bitmap load(String key) throws IOException {
        File file = new File(cache, key.replace('/', '-') + ".png");
        Bitmap saved = file.isFile() ? BitmapFactory.decodeFile(file.getPath()) : null;
        if (saved != null && System.currentTimeMillis() - file.lastModified() < TimeUnit.DAYS.toMillis(7)) return saved;
        HttpURLConnection http = (HttpURLConnection)new URL("https://tile.openstreetmap.org/" + key + ".png").openConnection();
        http.setRequestProperty("User-Agent", agent);
        http.setConnectTimeout(6000);
        http.setReadTimeout(8000);
        try (InputStream stream = http.getInputStream()) {
            Bitmap image = BitmapFactory.decodeStream(stream);
            if (image == null || image.getWidth() != 256 || image.getHeight() != 256) return saved;
            if (cache.isDirectory() || cache.mkdirs()) {
                try (OutputStream out = new FileOutputStream(file)) {
                    image.compress(Bitmap.CompressFormat.PNG, 100, out);
                } catch (IOException ignored) { file.delete(); }
            }
            return image;
        } catch (IOException unavailable) {
            return saved;
        } finally {
            http.disconnect();
        }
    }

    void stop() {
        stopped = true;
        workers.shutdownNow();
        images.evictAll();
    }
}
