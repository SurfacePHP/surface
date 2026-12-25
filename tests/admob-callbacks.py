#!/usr/bin/env python3
"""Drive the real Android plugin with synchronous JVM test doubles and a manual clock.

The Android APK test separately compiles against the pinned Google dependency.
These doubles never go into an APK or a Composer package.
"""
import argparse
import hashlib
from pathlib import Path
import subprocess as sp
import tempfile


ROOT = Path(__file__).resolve().parents[1]
HOST = ROOT / "platform/android/SurfacePlugin.java"
ADS = "com.google.android.gms.ads."

STUBS = {
    "android.content.Intent": "class Intent {}",
    "android.app.Activity": """
        class Activity {
            public boolean focus = true, destroyed;
            public ViewGroup content = new ViewGroup();
            public Activity getApplicationContext() { return this; }
            public boolean hasWindowFocus() { return focus; }
            public boolean isFinishing() { return false; }
            public boolean isDestroyed() { return destroyed; }
            public Window getWindow() { return new Window(); }
            public void addContentView(AdView view, Object layout) {
                if (content.view != null) throw new AssertionError("Duplicate banner");
                view.parent = content;
                content.view = view;
            }
        }
    """,
    "android.os.Looper": "class Looper { public static Looper getMainLooper() { return new Looper(); } }",
    "android.os.Handler": """
        class Handler {
            static final Map<Runnable, Long> pending = new HashMap<>();
            public Handler(android.os.Looper looper) {}
            public void post(Runnable fn) { fn.run(); }
            public void postDelayed(Runnable fn, long delay) {
                if (pending.put(fn, delay) != null) throw new AssertionError("Duplicate deadline");
            }
            public void removeCallbacks(Runnable fn) { pending.remove(fn); }
            public static void fire(long ms) {
                if (pending.size() != 1 || !pending.containsValue(ms)) throw new AssertionError("Wrong deadline");
                pending.keySet().iterator().next().run();
            }
            public static void idle() {
                if (!pending.isEmpty()) throw new AssertionError("Leaked deadline");
            }
        }
    """,
    "android.view.Gravity": "class Gravity { public static int BOTTOM, CENTER_HORIZONTAL; }",
    "android.view.ViewGroup": """
        class ViewGroup {
            public AdView view;
            public void removeView(AdView old) {
                if (view != old) throw new AssertionError();
                view = null;
                old.parent = null;
            }
        }
    """,
    "android.view.Window": """
        class Window {
            public Window getDecorView() { return this; }
            public WindowInsets getRootWindowInsets() { return null; }
        }
    """,
    "android.view.WindowInsets": """
        class WindowInsets {
            public int bottom;
            public WindowInsets getInsets(int n) { return this; }
            public static class Type { public static int systemBars() { return 0; } }
        }
    """,
    "android.widget.FrameLayout": """
        class FrameLayout {
            public static class LayoutParams {
                public int bottomMargin;
                public LayoutParams(int a, int b, int c) {}
            }
        }
    """,
    "org.json.JSONException": "class JSONException extends Exception {}",
    "org.json.JSONObject": """
        class JSONObject {
            private final Map<String, Object> map = new HashMap<>();
            public JSONObject put(String key, Object value) throws JSONException {
                map.put(key, value);
                return this;
            }
            public Object opt(String key) { return map.get(key); }
            public boolean has(String key) { return map.containsKey(key); }
            public String optString(String key, String fallback) { return (String) map.getOrDefault(key, fallback); }
        }
    """,
    ADS + "MobileAds": """
        class MobileAds {
            public static Consumer<Object> initialized;
            public static boolean fail;
            public static void initialize(Activity host, Consumer<Object> result) {
                if (fail) throw new IllegalStateException();
                initialized = result;
            }
        }
    """,
    ADS + "AdRequest": """
        class AdRequest {
            public static class Builder { public AdRequest build() { return new AdRequest(); } }
        }
    """,
    ADS + "AdSize": "class AdSize { public static final AdSize BANNER = new AdSize(); }",
    ADS + "AdError": "class AdError { public int getCode() { return 2; } }",
    ADS + "LoadAdError": "class LoadAdError extends AdError {}",
    ADS + "AdListener": """
        class AdListener {
            public void onAdLoaded() {}
            public void onAdFailedToLoad(LoadAdError e) {}
        }
    """,
    ADS + "AdView": """
        class AdView {
            public static boolean fail;
            public boolean destroyed;
            public AdListener listener;
            public ViewGroup parent;
            public AdView(Activity host) {}
            public void setAdSize(AdSize size) {}
            public void setAdUnitId(String id) { assert id.equals("ca-app-pub-3940256099942544/6300978111"); }
            public void setAdListener(AdListener value) { listener = value; }
            public void loadAd(AdRequest request) { if (fail) throw new IllegalStateException(); }
            public ViewGroup getParent() { return parent; }
            public void destroy() { assert !destroyed; destroyed = true; }
        }
    """,
    ADS + "FullScreenContentCallback": """
        class FullScreenContentCallback {
            public void onAdFailedToShowFullScreenContent(AdError error) {}
            public void onAdDismissedFullScreenContent() {}
        }
    """,
    ADS + "rewarded.RewardItem": """
        class RewardItem {
            public int getAmount() { return 2; }
            public String getType() { return "demo"; }
        }
    """,
}

for kind in ["Rewarded", "Interstitial"]:
    name = kind + "Ad"
    qualified = ADS + kind.lower() + "." + name
    STUBS[qualified + "LoadCallback"] = f"""
        class {name}LoadCallback {{
            public void onAdLoaded({name} ad) {{}}
            public void onAdFailedToLoad(LoadAdError error) {{}}
        }}
    """
    params = ", Consumer<RewardItem> listener" if kind == "Rewarded" else ""
    statement = "reward = listener;" if params else ""
    STUBS[qualified] = f"""
        class {name} {{
            public static {name}LoadCallback result;
            public static boolean fail;
            public FullScreenContentCallback callback;
            public Consumer<RewardItem> reward;
            public boolean visible;
            public static void load(Activity host, String unit, AdRequest request, {name}LoadCallback cb) {{
                assert unit.equals("ca-app-pub-3940256099942544/{'5224354917' if params else '1033173712'}");
                if (fail) throw new IllegalStateException();
                result = cb;
            }}
            public void setFullScreenContentCallback(FullScreenContentCallback cb) {{ callback = cb; }}
            public void show(Activity host{params}) {{
                if (fail) throw new IllegalStateException();
                assert !visible;
                visible = true;
                {statement}
            }}
        }}
    """


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, default=ROOT / "plugins", help="Directory containing admob")
    plugin = parser.parse_args().source / "admob/android/AdMob.java"
    imports = """import java.util.*;
import java.util.function.Consumer;
import android.app.Activity;
import android.view.*;
import com.google.android.gms.ads.*;
import com.google.android.gms.ads.rewarded.RewardItem;
"""
    test = ROOT / "tests/AdMobCallbacks.java"
    with tempfile.TemporaryDirectory(prefix="surface-ads-") as tmp:
        work = Path(tmp)
        for name, body in STUBS.items():
            package, cls = name.rsplit(".", 1)
            file = work / (cls + ".java")
            file.write_text(f"package {package};\n{imports}public {body.strip()}\n")
        for path in (plugin, HOST, test, Path(__file__)):
            print(path.name, hashlib.sha256(path.read_bytes()).hexdigest(), flush=True)
        sp.run(["javac", "-J-Xmx192m", "-J-XX:ActiveProcessorCount=1", "-J-XX:+UseSerialGC",
                "--release", "8", "-d", work, plugin, HOST, test, *work.glob("*.java")],
               check=True, timeout=45)
        sp.run(["java", "-Xmx128m", "-XX:ActiveProcessorCount=1", "-XX:+UseSerialGC",
                "-ea", "-cp", work, "AdMobCallbacks"], check=True, timeout=15)


if __name__ == "__main__":
    main()
