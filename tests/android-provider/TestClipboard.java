package dev.surfacephp.fixture;

import android.app.Activity;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.util.Log;

/** A second foreground process checks only the known test value. */
public final class TestClipboard extends Activity {
    private boolean checked;

    @Override public void onWindowFocusChanged(boolean focused) {
        super.onWindowFocusChanged(focused);
        if (!focused || checked) return;
        checked = true;
        ClipboardManager clipboard = getSystemService(ClipboardManager.class);
        ClipData clip = clipboard.getPrimaryClip();
        if (clip != null && clip.getItemCount() == 1 && "Test Ω ✨\nSecond".contentEquals(clip.getItemAt(0).getText())) {
            clipboard.setPrimaryClip(ClipData.newPlainText("", "Set by fixture"));
            Log.i("SurfaceFixture", "Clipboard verified");
        }
        finish();
    }
}
