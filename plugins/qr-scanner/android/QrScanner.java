package dev.surfacephp.plugins.scanner;

import android.Manifest;
import android.app.Activity;
import android.app.Dialog;
import android.content.pm.PackageManager;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Matrix;
import android.graphics.Paint;
import android.graphics.Path;
import android.graphics.RectF;
import android.graphics.SurfaceTexture;
import android.graphics.drawable.GradientDrawable;
import android.hardware.Camera;
import android.os.Handler;
import android.os.Looper;
import android.view.Gravity;
import android.view.TextureView;
import android.view.View;
import android.view.Window;
import android.view.WindowManager;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.TextView;
import static android.view.ViewGroup.LayoutParams.MATCH_PARENT;
import static android.view.ViewGroup.LayoutParams.WRAP_CONTENT;
import dev.surfacephp.app.SurfacePlugin;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.function.Consumer;
import org.json.JSONObject;

/** A user-initiated, on-device QR scanner. Camera frames never leave the phone. */
@SuppressWarnings("deprecation")
public final class QrScanner implements SurfacePlugin {
    private boolean includeBarcodes;
    private static int serial;
    private int permissionCode;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable timeout = () -> finish(false, "QR scan timed out");
    private Activity activity;
    private Consumer<JSONObject> pending;
    private Dialog dialog;
    private Camera camera;
    private ExecutorService decoder;
    private static final int MINT = 0xff64f5c1;
    private int frameWidth, frameHeight;

    private int dp(int value) {
        return Math.round(value * activity.getResources().getDisplayMetrics().density);
    }

    private Button control(String title, View.OnClickListener listener) {
        Button button = new Button(activity);
        button.setText(title);
        button.setTextSize(15);
        button.setAllCaps(false);
        button.setTextColor(Color.WHITE);
        button.setPadding(dp(16), 0, dp(16), 0);
        button.setMinWidth(0);
        button.setMinimumWidth(0);
        GradientDrawable pill = new GradientDrawable();
        pill.setCornerRadius(dp(26));
        pill.setColor(0xe6212d38);
        button.setBackground(pill);
        button.setOnClickListener(listener);
        LinearLayout.LayoutParams params = new LinearLayout.LayoutParams(WRAP_CONTENT, dp(48));
        params.setMargins(dp(4), 0, dp(4), 0);
        button.setLayoutParams(params);
        return button;
    }

    private View guide() {
        final int radius = dp(22), corner = dp(40);
        return new View(activity) {
            final Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG);
            final Path mask = new Path();
            final Path bracket = new Path();
            @Override protected void onSizeChanged(int w, int h, int oldW, int oldH) {
                float half = Math.min(w * .37f, Math.max(h * .2f, h / 2f - radius * 5));
                RectF box = new RectF(w / 2f - half, h / 2f - half, w / 2f + half, h / 2f + half);
                mask.reset();
                mask.setFillType(Path.FillType.EVEN_ODD);
                mask.addRect(0, 0, w, h, Path.Direction.CW);
                mask.addRoundRect(box, radius, radius, Path.Direction.CW);
                bracket.reset();
                bracket.moveTo(box.left, box.top + corner);
                bracket.arcTo(box.left, box.top, box.left + 2 * radius, box.top + 2 * radius, 180, 90, false);
                bracket.lineTo(box.left + corner, box.top);
            }
            @Override protected void onDraw(Canvas canvas) {
                paint.setStyle(Paint.Style.FILL);
                paint.setColor(0xaa060e18);
                canvas.drawPath(mask, paint);
                paint.setStyle(Paint.Style.STROKE);
                paint.setStrokeCap(Paint.Cap.ROUND);
                paint.setStrokeWidth(Math.max(3, radius / 5f));
                paint.setColor(MINT);
                canvas.save();
                for (int i = 0; i < 4; ++i) {
                    canvas.drawPath(bracket, paint);
                    canvas.rotate(90, getWidth() / 2f, getHeight() / 2f);
                }
                canvas.restore();
            }
        };
    }

    @Override
    public void call(Activity activity, String operation, JSONObject payload, Consumer<JSONObject> complete) {
        if (!"scan".equals(operation)) {
            complete.accept(result(false, "Unknown QR operation"));
            return;
        }
        if (pending != null) {
            complete.accept(result(false, "A QR scan is already open"));
            return;
        }
        if (payload.has("includeBarcodes") && !(payload.opt("includeBarcodes") instanceof Boolean)) {
            complete.accept(result(false, "includeBarcodes must be a boolean"));
            return;
        }
        includeBarcodes = payload.optBoolean("includeBarcodes", false);
        this.activity = activity;
        pending = complete;
        try {
            if (activity.checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                permissionCode = 0x7500 | (++serial & 0xff);
                ui.postDelayed(timeout, 120_000);
                activity.requestPermissions(new String[]{Manifest.permission.CAMERA}, permissionCode);
            } else {
                open();
            }
        } catch (RuntimeException error) {
            finish(false, "Unable to start scanner");
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] results) {
        if (requestCode != permissionCode || permissionCode == 0 || pending == null) return;
        try {
            if (results.length == 1 && permissions.length == 1 && Manifest.permission.CAMERA.equals(permissions[0])
                    && results[0] == PackageManager.PERMISSION_GRANTED
                    && activity.checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) {
                open();
            } else {
                finish(false, "Camera permission was denied");
            }
        } catch (RuntimeException failure) {
            finish(false, "Unable to start scanner");
        }
    }

    private void open() {
        permissionCode = 0;
        ui.removeCallbacks(timeout);
        ui.postDelayed(timeout, 150_000);
        decoder = Executors.newSingleThreadExecutor();
        dialog = new Dialog(activity, android.R.style.Theme_Material_NoActionBar);
        Dialog current = dialog;
        Window window = dialog.getWindow();
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        window.setStatusBarColor(Color.BLACK);
        window.setNavigationBarColor(Color.BLACK);
        FrameLayout layout = new FrameLayout(activity);
        layout.setBackgroundColor(Color.BLACK);
        TextureView preview = new TextureView(activity);
        layout.addView(preview, MATCH_PARENT, MATCH_PARENT);
        layout.addView(guide(), MATCH_PARENT, MATCH_PARENT);
        TextView label = new TextView(activity);
        label.setText(includeBarcodes ? "Scan a QR code or barcode" : "Scan a QR code");
        label.setTextColor(Color.WHITE);
        label.setTextSize(22);
        label.setTypeface(android.graphics.Typeface.DEFAULT_BOLD);
        label.setGravity(Gravity.CENTER);
        label.setPadding(dp(12), dp(24), dp(12), 0);
        layout.addView(label, new FrameLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT, Gravity.TOP));
        LinearLayout controls = new LinearLayout(activity);
        controls.setGravity(Gravity.CENTER);
        controls.setPadding(0, 0, 0, dp(24));
        Button light = control("Flash", view -> toggleLight((Button) view));
        Button zoom = control("1×", view -> toggleZoom((Button) view));
        light.setVisibility(View.GONE);
        zoom.setVisibility(View.GONE);
        controls.addView(light);
        controls.addView(zoom);
        controls.addView(control("Cancel", view -> {
            if (dialog == current) finish(true, null);
        }));
        layout.addView(controls, new FrameLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT, Gravity.BOTTOM));
        preview.setSurfaceTextureListener(new TextureView.SurfaceTextureListener() {
            @Override public void onSurfaceTextureAvailable(SurfaceTexture surface, int width, int height) {
                if (dialog != current) return;
                try {
                    Camera.CameraInfo info = new Camera.CameraInfo();
                    int id = 0;
                    for (int i = 0; i < Camera.getNumberOfCameras(); i++) {
                        Camera.getCameraInfo(i, info);
                        if (info.facing == Camera.CameraInfo.CAMERA_FACING_BACK) { id = i; break; }
                    }
                    Camera.getCameraInfo(id, info);
                    camera = Camera.open(id);
                    Camera.Parameters parameters = camera.getParameters();
                    Camera.Size selected = parameters.getPreviewSize();
                    long best = Long.MAX_VALUE;
                    for (Camera.Size size : parameters.getSupportedPreviewSizes()) {
                        long score = Math.abs(size.width - 1280) + Math.abs(size.height - 720);
                        if (score < best) {
                            selected = size;
                            best = score;
                        }
                    }
                    frameWidth = selected.width;
                    frameHeight = selected.height;
                    parameters.setPreviewSize(frameWidth, frameHeight);
                    if (parameters.getSupportedFocusModes().contains(Camera.Parameters.FOCUS_MODE_CONTINUOUS_PICTURE)) {
                        parameters.setFocusMode(Camera.Parameters.FOCUS_MODE_CONTINUOUS_PICTURE);
                    }
                    camera.setParameters(parameters);
                    light.setVisibility(parameters.getSupportedFlashModes() != null &&
                        parameters.getSupportedFlashModes().contains(Camera.Parameters.FLASH_MODE_TORCH) ? View.VISIBLE : View.GONE);
                    zoom.setVisibility(parameters.isZoomSupported() && parameters.getMaxZoom() > 0 ? View.VISIBLE : View.GONE);
                    preview.setTag(info);
                    fit(preview, width, height);
                    camera.setPreviewTexture(surface);
                    camera.startPreview();
                    nextFrame();
                } catch (Exception error) {
                    finish(false, "Camera is unavailable");
                }
            }
            @Override public void onSurfaceTextureSizeChanged(SurfaceTexture surface, int w, int h) {
                if (dialog == current && camera != null) {
                    try { fit(preview, w, h); }
                    catch (RuntimeException failure) { finish(false, "Camera is unavailable"); }
                }
            }
            @Override public void onSurfaceTextureUpdated(SurfaceTexture surface) {}
            @Override public boolean onSurfaceTextureDestroyed(SurfaceTexture surface) {
                if (dialog == current) releaseCamera();
                return true;
            }
        });
        dialog.setContentView(layout);
        dialog.setOnDismissListener(value -> {
            if (dialog == current) finish(true, null);
        });
        dialog.show();
        window.setLayout(MATCH_PARENT, MATCH_PARENT);
    }

    private void fit(TextureView preview, int width, int height) {
        Camera.CameraInfo info = (Camera.CameraInfo) preview.getTag();
        int rotation = activity.getWindowManager().getDefaultDisplay().getRotation() * 90;
        int angle = info.facing == Camera.CameraInfo.CAMERA_FACING_FRONT
            ? (360 - (info.orientation + rotation) % 360) % 360
            : (info.orientation - rotation + 360) % 360;
        camera.setDisplayOrientation(angle);
        float ratio = angle % 180 == 0 ? (float) frameWidth / frameHeight : (float) frameHeight / frameWidth;
        float scale = ratio * height / width;
        Matrix matrix = new Matrix();
        matrix.setScale(Math.max(1, scale), Math.max(1, 1 / scale), width / 2f, height / 2f);
        preview.setTransform(matrix);
    }

    private void toggleLight(Button button) {
        if (camera == null) return;
        try {
            Camera.Parameters p = camera.getParameters();
            boolean enable = !Camera.Parameters.FLASH_MODE_TORCH.equals(p.getFlashMode());
            p.setFlashMode(enable ? Camera.Parameters.FLASH_MODE_TORCH : Camera.Parameters.FLASH_MODE_OFF);
            camera.setParameters(p);
            button.setText(enable ? "Flash on" : "Flash");
            button.setTextColor(enable ? MINT : Color.WHITE);
        } catch (RuntimeException unavailable) {
            button.setEnabled(false);
        }
    }

    private void toggleZoom(Button button) {
        if (camera == null) return;
        try {
            Camera.Parameters p = camera.getParameters();
            int index = 0;
            if (p.getZoom() == 0) {
                while (index < p.getMaxZoom() && p.getZoomRatios().get(index) < 200) index++;
            }
            p.setZoom(index);
            camera.setParameters(p);
            button.setText(Math.round(p.getZoomRatios().get(index) / 100f) + "×");
            button.setTextColor(index == 0 ? Color.WHITE : MINT);
        } catch (RuntimeException unavailable) {
            button.setEnabled(false);
        }
    }

    private void nextFrame() {
        if (camera == null || pending == null || decoder == null) return;
        try {
            camera.setOneShotPreviewCallback(this::decodeFrame);
        } catch (RuntimeException failure) {
            finish(false, "Camera frame unavailable");
        }
    }

    private void decodeFrame(byte[] data, Camera source) {
        if (pending == null || decoder == null || source != camera) return;
        Consumer<JSONObject> session = pending;
        boolean allFormats = includeBarcodes;
        int width = frameWidth, height = frameHeight;
        if (data == null || data.length < width * height) {
            finish(false, "Camera frame unavailable");
            return;
        }
        decoder.execute(() -> {
            String decoded;
            try {
                decoded = Decoder.read(data, width, height, allFormats);
            } catch (RuntimeException error) {
                ui.post(() -> {
                    if (pending == session && source == camera) finish(false, "Cannot decode camera frame");
                });
                return;
            }
            ui.post(() -> {
                if (pending != session || source != camera) return;
                if (decoded != null) finish(true, decoded);
                else nextFrame();
            });
        });
    }

    private void releaseCamera() {
        if (camera != null) {
            Camera current = camera;
            camera = null;
            try {
                current.setPreviewCallback(null);
                current.stopPreview();
            } catch (RuntimeException ignored) {
            } finally {
                try { current.release(); } catch (RuntimeException ignored) {}
            }
        }
    }

    @Override
    public void onHostStopped() {
        finish(true, null);
    }

    @Override public void onHostDestroyed() { finish(true, null); }

    private void finish(boolean ok, String value) {
        Consumer<JSONObject> complete = pending;
        if (complete == null) return;
        pending = null;
        permissionCode = 0;
        ui.removeCallbacks(timeout);
        activity = null;
        releaseCamera();
        if (decoder != null) {
            decoder.shutdownNow();
            decoder = null;
        }
        if (dialog != null) {
            Dialog current = dialog;
            dialog = null;
            try { current.dismiss(); } catch (RuntimeException ignored) {}
        }
        complete.accept(result(ok, value));
    }

    private static JSONObject result(boolean ok, String value) {
        JSONObject object = new JSONObject();
        try {
            object.put("ok", ok);
            object.put(ok ? "value" : "error", value == null ? JSONObject.NULL : value);
        } catch (Exception impossible) { throw new IllegalStateException(impossible); }
        return object;
    }
}
