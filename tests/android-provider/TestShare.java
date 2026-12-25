package dev.surfacephp.fixture;

import android.app.Activity;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.util.Log;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.HashSet;
import java.util.Set;

public final class TestShare extends Activity {
    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        Intent intent = getIntent();
        try {
            if (!"text/plain".equals(intent.getType())) throw new IllegalArgumentException();
            if (Intent.ACTION_SEND.equals(intent.getAction())) {
                if (!"Surface chooser test".equals(intent.getStringExtra(Intent.EXTRA_TEXT))) {
                    throw new IllegalArgumentException();
                }
                Log.i("SurfaceFixture", "Text verified");
            } else if (Intent.ACTION_SEND_MULTIPLE.equals(intent.getAction())) {
                if (intent.getClipData().getItemCount() != 2
                        || (intent.getFlags() & Intent.FLAG_GRANT_WRITE_URI_PERMISSION) != 0) {
                    throw new IllegalArgumentException();
                }
                Set<String> samples = new HashSet<>();
                for (int i = 0; i < 2; i++) {
                    Uri uri = intent.getClipData().getItemAt(i).getUri();
                    if (!"dev.surfacephp.extensions.files".equals(uri.getAuthority())) throw new IllegalArgumentException();
                    try (InputStream in = getContentResolver().openInputStream(uri)) {
                        samples.add(new String(in.readNBytes(64), StandardCharsets.UTF_8));
                    }
                }
                if (!samples.equals(Set.of("Surface Alpha\n", "Surface Bravo\n"))) throw new IllegalArgumentException();
                Log.i("SurfaceFixture", "Files verified");
            }
        } catch (Exception invalid) {
            Log.e("SurfaceFixture", "Share verification failed", invalid);
        } finally {
            finish();
        }
    }
}
