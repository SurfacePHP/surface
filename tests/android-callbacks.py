#!/usr/bin/env python3
"""Compile public plugins against API 36, then run callback tests with inert JVM services."""
import argparse
import hashlib
import os
from pathlib import Path
import subprocess as sp
import tempfile
import urllib.request


ROOT = Path(__file__).resolve().parents[1]
JSON_URL = ("https://repo.maven.apache.org/maven2/com/vaadin/external/google/android-json/"
            "0.0.20131108.vaadin1/android-json-0.0.20131108.vaadin1.jar")
JSON_SHA = "dfb7bae2f404cfe0b72b4d23944698cb716b7665171812a0a4d0f5926c0fac79"
ZXING_SHA = "8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82"
PACKAGES = ("biometrics", "ble", "calendar", "camera", "contacts", "files", "location", "nfc", "notifications",
            "permissions", "qr-scanner", "secure-storage", "text-to-speech")
IMPORTS = """import java.util.*;
import java.util.concurrent.*;
import java.util.function.Consumer;
import android.app.*;
import android.content.*;
import android.os.*;
import android.net.Uri;
import android.nfc.*;
import android.content.pm.*;
"""
STUBS = {
    "android.content.Context": """
        class Context {
            public final Set<String> granted = new HashSet<>();
            public final Map<Class<?>, Object> services = new HashMap<>();
            public int checkSelfPermission(String p) { return granted.contains(p) ? 0 : -1; }
            public Context getApplicationContext() { return this; }
            public <T> T getSystemService(Class<T> c) { return c.cast(services.get(c)); }
            public Looper getMainLooper() { return Looper.getMainLooper(); }
            public Executor getMainExecutor() { return Runnable::run; }
            public String getPackageName() { return "test.app"; }
            public java.io.File getFilesDir() { return new java.io.File("files"); }
            public java.io.File getCacheDir() { return new java.io.File("cache"); }
            public final ContentResolver resolver = new ContentResolver();
            public final TestPreferences preferences = new TestPreferences();
            public SharedPreferences getSharedPreferences(String name, int mode) {
                assert "surface_secure_storage".equals(name) && mode == 0;
                if (preferences.block) {
                    preferences.entered.countDown();
                    try { assert preferences.release.await(5, TimeUnit.SECONDS); }
                    catch (InterruptedException e) { throw new IllegalStateException(); }
                }
                return preferences;
            }
            public ContentResolver getContentResolver() { return resolver; }
            public PackageManager getPackageManager() { return new PackageManager(); }
        }
    """,
    "android.content.SharedPreferences": """
        interface SharedPreferences {
            String getString(String key, String fallback);
            Editor edit();
            interface Editor {
                Editor putString(String key, String value);
                Editor remove(String key);
                boolean commit();
            }
        }
    """,
    "android.content.TestPreferences": """
        class TestPreferences implements SharedPreferences, SharedPreferences.Editor {
            public final CountDownLatch entered = new CountDownLatch(1), release = new CountDownLatch(1);
            public volatile boolean block, blockCommit, fail;
            public volatile String stored;
            public volatile int commits;
            public String getString(String key, String fallback) {
                if (fail) throw new IllegalArgumentException("Private provider message");
                return stored == null ? fallback : stored;
            }
            public Editor edit() { return this; }
            public Editor putString(String key, String value) { throw new AssertionError("No writes in JVM fixture"); }
            public Editor remove(String key) { return this; }
            public boolean commit() {
                if (blockCommit) {
                    entered.countDown();
                    try { assert release.await(5, TimeUnit.SECONDS); }
                    catch (InterruptedException e) { throw new IllegalStateException(); }
                }
                ++commits;
                if (!fail) stored = null;
                return !fail;
            }
        }
    """,
    "android.app.Activity": """
        class Activity extends Context {
            public boolean destroyed, fail;
            public int code = -1;
            public String[] permissions;
            public Application.ActivityLifecycleCallbacks current;
            public boolean isDestroyed() { return destroyed; }
            public boolean isFinishing() { return destroyed; }
            public boolean hasWindowFocus() { return !destroyed; }
            public void startActivityForResult(Intent i, int c) {
                if (fail) throw new IllegalStateException();
                code = c;
            }
            public void requestPermissions(String[] p, int c) {
                if (fail) throw new IllegalStateException();
                permissions = p; code = c;
            }
            public boolean shouldShowRequestPermissionRationale(String p) { return false; }
            public void registerActivityLifecycleCallbacks(Application.ActivityLifecycleCallbacks l) {
                assert current == null; current = l;
            }
            public void unregisterActivityLifecycleCallbacks(Application.ActivityLifecycleCallbacks l) {
                assert l == current; current = null;
            }
        }
    """,
    "android.content.pm.PackageManager": """
        class PackageManager {
            public PackageInfo getPackageInfo(String name, int flags) { return new PackageInfo(); }
            public PermissionInfo getPermissionInfo(String name, int flags) { return new PermissionInfo(); }
        }
    """,
    "android.content.pm.PackageInfo": 'class PackageInfo { public String[] requestedPermissions = {"android.permission.CAMERA"}; }',
    "android.content.pm.PermissionInfo": "class PermissionInfo { public int getProtection() { return 1; } }",
    "android.content.Intent": """
        class Intent {
            private Uri uri;
            public Intent(String action) {}
            public Intent(String action, Uri data) { uri = data; }
            public Uri getData() { return uri; }
            public ClipData getClipData() { return null; }
            public Intent addCategory(String category) { return this; }
            public Intent setType(String type) { return this; }
            public Intent addFlags(int flags) { return this; }
            public Intent putExtra(String key, String v) { return this; }
            public Intent putExtra(String key, boolean v) { return this; }
            public Intent putExtra(String key, long v) { return this; }
            public Intent putExtra(String key, Parcelable v) { return this; }
            public void setClipData(ClipData data) {}
        }
    """,
    "android.net.Uri": """
        class Uri implements Parcelable {
            public String getScheme() { return "content"; }
            public String getAuthority() { return "com.android.contacts"; }
            public static class Builder {
                public Builder scheme(String s) { return this; }
                public Builder authority(String s) { return this; }
                public Builder appendPath(String s) { return this; }
                public Uri build() { return new Uri(); }
            }
            public int describeContents() { return 0; }
            public void writeToParcel(Parcel dest, int flags) {}
        }
    """,
    "android.content.ClipData": "class ClipData { public static ClipData newRawUri(CharSequence label, Uri uri) { return new ClipData(); } }",
    "android.provider.ContactsContract": """
        class ContactsContract {
            public static class RawContacts { public static final Uri CONTENT_URI = new Uri(); }
            public static class CommonDataKinds {
                public static class Phone { public static final Uri CONTENT_URI = new Uri(); }
            }
        }
    """,
    "android.provider.CalendarContract": """
        class CalendarContract {
            public static class Events { public static final Uri CONTENT_URI = new Uri(); }
        }
    """,
    "android.os.Looper": "class Looper { public static Looper getMainLooper() { return new Looper(); } }",
    "android.os.CancellationSignal": """
        class CancellationSignal {
            public volatile boolean cancelled;
            public boolean isCanceled() { return cancelled; }
            public void cancel() { assert !cancelled; cancelled = true; }
        }
    """,
    "android.hardware.biometrics.BiometricManager": """
        class BiometricManager {
            public static class Authenticators { public static final int BIOMETRIC_STRONG = 15; }
            public static final int BIOMETRIC_SUCCESS = 0, BIOMETRIC_ERROR_HW_UNAVAILABLE = 1,
                BIOMETRIC_ERROR_NONE_ENROLLED = 11, BIOMETRIC_ERROR_NO_HARDWARE = 12;
            public int status = BIOMETRIC_SUCCESS;
            public boolean fail;
            public int canAuthenticate(int allowed) {
                assert allowed == Authenticators.BIOMETRIC_STRONG;
                if (fail) throw new SecurityException("Private service message");
                return status;
            }
        }
    """,
    "android.hardware.biometrics.BiometricPrompt": """
        class BiometricPrompt {
            public static final int BIOMETRIC_ERROR_HW_UNAVAILABLE = 1, BIOMETRIC_ERROR_CANCELED = 5,
                BIOMETRIC_ERROR_LOCKOUT = 7, BIOMETRIC_ERROR_LOCKOUT_PERMANENT = 9,
                BIOMETRIC_ERROR_USER_CANCELED = 10;
            public static BiometricPrompt last;
            public static boolean fail;
            public CancellationSignal signal;
            public AuthenticationCallback callback;
            public DialogInterface.OnClickListener negative;
            public static class AuthenticationResult {}
            public static class AuthenticationCallback {
                public void onAuthenticationSucceeded(AuthenticationResult result) {}
                public void onAuthenticationError(int code, CharSequence message) {}
                public void onAuthenticationFailed() {}
            }
            public static class Builder {
                private final BiometricPrompt prompt = new BiometricPrompt();
                private int allowed;
                public Builder(Context context) {}
                public Builder setTitle(CharSequence title) { assert "Unlock".contentEquals(title); return this; }
                public Builder setAllowedAuthenticators(int mask) { allowed = mask; return this; }
                public Builder setNegativeButton(CharSequence text, Executor executor, DialogInterface.OnClickListener cb) {
                    prompt.negative = cb; return this;
                }
                public BiometricPrompt build() {
                    assert allowed == BiometricManager.Authenticators.BIOMETRIC_STRONG && prompt.negative != null;
                    return prompt;
                }
            }
            public void authenticate(CancellationSignal token, Executor executor, AuthenticationCallback cb) {
                signal = token; callback = cb; last = this;
                if (fail) throw new IllegalStateException("Private prompt message");
            }
        }
    """,
    "android.database.Cursor": """
        interface Cursor extends java.io.Closeable {
            boolean moveToFirst();
            int getColumnIndex(String name);
            boolean isNull(int column);
            String getString(int column);
            long getLong(int column);
            void close();
        }
    """,
    "android.content.ContentResolver": """
        class ContentResolver {
            public long size = 3;
            public volatile int closed;
            public volatile boolean hold, nullPhone;
            public volatile CancellationSignal token;
            public java.io.InputStream input;
            public final CountDownLatch entered = new CountDownLatch(1), release = new CountDownLatch(1);
            public android.database.Cursor query(Uri uri, String[] fields, String selection, String[] args,
                    String order, CancellationSignal signal) {
                token = signal;
                if (hold) {
                    entered.countDown();
                    try { assert release.await(3, TimeUnit.SECONDS); }
                    catch (InterruptedException e) { throw new IllegalStateException(); }
                }
                return new android.database.Cursor() {
                    public boolean moveToFirst() { return true; }
                    public int getColumnIndex(String name) { return "_display_name".equals(name) ? 0 : 1; }
                    public boolean isNull(int i) { return i == 1 && nullPhone; }
                    public String getString(int i) { return i == 0 ? "Sample" : "123"; }
                    public long getLong(int i) { return size; }
                    public void close() { ++closed; }
                };
            }
            public String getType(Uri uri) { return "text/plain"; }
            public android.content.res.AssetFileDescriptor openAssetFileDescriptor(Uri uri, String mode,
                    CancellationSignal signal) {
                token = signal;
                assert mode.equals("r");
                return new android.content.res.AssetFileDescriptor(input);
            }
        }
    """,
    "android.content.res.AssetFileDescriptor": """
        class AssetFileDescriptor implements java.io.Closeable {
            private final java.io.InputStream input;
            public AssetFileDescriptor(java.io.InputStream input) { this.input = input; }
            public java.io.FileInputStream createInputStream() throws java.io.IOException {
                return new java.io.FileInputStream(java.io.FileDescriptor.in) {
                    public int read(byte[] b) throws java.io.IOException { return input.read(b); }
                    public void close() throws java.io.IOException { input.close(); }
                };
            }
            public void close() throws java.io.IOException { input.close(); }
        }
    """,
    "android.util.Base64": """
        class Base64 {
            public static byte[] decode(String data, int flags) {
                return java.util.Base64.getDecoder().decode(data);
            }
            public static String encodeToString(byte[] b, int start, int count, int flags) {
                return java.util.Base64.getEncoder().encodeToString(Arrays.copyOfRange(b, start, start + count));
            }
            public static String encodeToString(byte[] b, int flags) {
                return encodeToString(b, 0, b.length, flags);
            }
        }
    """,
    "android.os.Handler": """
        class Handler {
            static final Map<Runnable, Long> timers = Collections.synchronizedMap(new LinkedHashMap<>());
            static final BlockingQueue<Runnable> events = new LinkedBlockingQueue<>();
            public static boolean rejectTimers;
            public Handler(Looper l) {}
            public boolean post(Runnable r) { return events.add(r); }
            public boolean postDelayed(Runnable r, long ms) {
                if (rejectTimers) return false;
                assert timers.put(r, ms) == null; return true;
            }
            public void removeCallbacks(Runnable r) { timers.remove(r); }
            public static void next() throws Exception {
                Runnable action = events.poll(2, TimeUnit.SECONDS);
                assert action != null : "No event"; action.run();
            }
            public static void fire(long ms) {
                assert timers.size() == 1 && timers.containsValue(ms) : "Wrong deadline: " + timers.values();
                Runnable r = timers.keySet().iterator().next(); timers.remove(r); r.run();
            }
            public static void idle() {
                assert timers.isEmpty() && events.isEmpty() : "Leaked timers/events: " + timers.values();
            }
            public static void reset() { rejectTimers = false; timers.clear(); events.clear(); }
        }
    """,
    "android.location.Location": """
        class Location {
            public double lat = 10.5, lon = -5;
            public float accuracy = 6;
            public long time = 1724000000123L;
            public double getLatitude() { return lat; }
            public double getLongitude() { return lon; }
            public boolean hasAccuracy() { return true; }
            public float getAccuracy() { return accuracy; }
            public long getTime() { return time; }
        }
    """,
    "android.location.LocationManager": """
        class LocationManager {
            public boolean enabled;
            public CancellationSignal token;
            public Consumer<Location> receive;
            public boolean isLocationEnabled() { return enabled; }
            public boolean isProviderEnabled(String name) { return name.equals("fused"); }
            public void getCurrentLocation(String name, CancellationSignal signal, Executor main, Consumer<Location> cb) {
                assert enabled && name.equals("fused");
                token = signal; receive = cb;
            }
        }
    """,
    "android.nfc.NfcAdapter": """
        class NfcAdapter {
            public static NfcAdapter current;
            public static NfcAdapter getDefaultAdapter(Context c) { return current; }
            public interface ReaderCallback { void onTagDiscovered(Tag t); }
            public boolean enabled;
            public ReaderCallback listener;
            public boolean isEnabled() { return enabled; }
            public void enableReaderMode(Activity a, ReaderCallback cb, int flags, Bundle extras) {
                assert enabled && listener == null; listener = cb;
            }
            public void disableReaderMode(Activity a) { assert listener != null; listener = null; }
        }
    """,
    "android.nfc.Tag": """
        class Tag {
            public android.nfc.tech.Ndef connection;
            public byte[] getId() { return new byte[]{1, (byte)250}; }
            public String[] getTechList() { return new String[]{"android.nfc.tech.Ndef"}; }
        }
    """,
    "android.nfc.NdefRecord": """
        class NdefRecord {
            public byte[] bytes;
            public static final byte[] RTD_TEXT = new byte[]{84};
            public static NdefRecord createTextRecord(String lang, String s) {
                NdefRecord r = new NdefRecord();
                r.bytes = ("\\002en" + s).getBytes(java.nio.charset.StandardCharsets.UTF_8); return r;
            }
            public short getTnf() { return 1; }
            public Uri toUri() { return null; }
            public byte[] getType() { return RTD_TEXT; }
            public byte[] getPayload() { return bytes; }
        }
    """,
    "android.nfc.NdefMessage": """
        class NdefMessage {
            public NdefRecord record;
            public NdefMessage(NdefRecord first, NdefRecord... rest) { record = first; }
            public NdefRecord[] getRecords() { return new NdefRecord[]{record}; }
            public int getByteArrayLength() { return record.bytes.length + 5; }
        }
    """,
    "android.nfc.tech.Ndef": """
        class Ndef implements java.io.Closeable {
            public final CountDownLatch entered = new CountDownLatch(1), release = new CountDownLatch(1);
            public boolean hold, locked;
            public int writes;
            public volatile boolean closed;
            public NdefMessage message;
            public static Ndef get(Tag tag) { return tag.connection; }
            public NdefMessage getCachedNdefMessage() { return message; }
            public boolean isWritable() { return !locked; }
            public int getMaxSize() { return 128; }
            public void connect() throws java.io.IOException {
                entered.countDown();
                if (hold) {
                    try { release.await(4, TimeUnit.SECONDS); }
                    catch (InterruptedException e) { throw new java.io.IOException(); }
                }
            }
            public void writeNdefMessage(NdefMessage m) { ++writes; message = m; }
            public NdefMessage getNdefMessage() { return message; }
            public void close() { closed = true; release.countDown(); }
        }
    """,
    "android.speech.tts.TextToSpeech": """
        class TextToSpeech {
            public interface OnInitListener { void onInit(int status); }
            public static TextToSpeech last;
            public OnInitListener init;
            public boolean stopped, closed, failStop;
            public int calls;
            public TextToSpeech(Context c, OnInitListener l) { last = this; init = l; }
            public static int getMaxSpeechInputLength() { return 4000; }
            public int setSpeechRate(float value) { return 0; }
            public int setLanguage(Locale l) { return l.getLanguage().equals("en") ? 0 : -1; }
            public boolean isSpeaking() { return calls > 0 && !stopped; }
            public int speak(CharSequence s, int flag, Bundle b, String id) { ++calls; return 0; }
            public int stop() { stopped = true; if (failStop) throw new SecurityException(); return 0; }
            public void shutdown() { assert !closed; closed = true; }
        }
    """,
    "android.bluetooth.BluetoothManager": """
        class BluetoothManager {
            public BluetoothAdapter adapter = new BluetoothAdapter();
            public BluetoothAdapter getAdapter() { return adapter; }
        }
    """,
    "android.bluetooth.BluetoothAdapter": """
        class BluetoothAdapter { public boolean isEnabled() { return false; } }
    """,
}


def sha(file):
    return hashlib.sha256(file.read_bytes()).hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("json", type=Path, help="Pinned Vaadin Android JSON jar")
    parser.add_argument("--download", action="store_true", help="Get the pinned jar from Maven Central if absent")
    parser.add_argument("--sdk", type=Path, default=os.getenv("ANDROID_HOME", Path.home() / "Android/Sdk"))
    parser.add_argument("--zxing", type=Path, default=os.getenv("SURFACE_ZXING_JAR",
                        Path.home() / ".cache/surfacephp/android/zxing-core-3.5.3.jar"))
    parser.add_argument("--source", type=Path, default=ROOT / "plugins")
    args = parser.parse_args()
    if args.download and not args.json.exists():
        with urllib.request.urlopen(JSON_URL, timeout=30) as response:
            data = response.read(1024 * 1024)
        if hashlib.sha256(data).hexdigest() != JSON_SHA:
            raise ValueError("Unexpected download digest")
        with args.json.open("xb") as f:
            f.write(data)
    if sha(args.json) != JSON_SHA:
        parser.error("Unexpected Android JSON jar")
    if sha(args.zxing) != ZXING_SHA:
        parser.error("Expected ZXing Core 3.5.3")
    android = (args.sdk / "platforms/android-36/android.jar").resolve()
    sources = [ROOT / "platform/android/SurfacePlugin.java"]
    for package in PACKAGES:
        sources.extend(sorted((args.source / package / "android").rglob("*.java")))
    checks = Path(__file__).with_name("AndroidCallbacks.java")
    for item in [Path(__file__), checks, android, args.zxing, args.json, *sources]:
        print(item.name, sha(item), flush=True)
    with tempfile.TemporaryDirectory(prefix="surface-android-callbacks-") as t:
        tmp = Path(t)
        javac = ["javac", "-J-Xmx224m", "-J-XX:ActiveProcessorCount=1", "-J-XX:+UseSerialGC", "--release", "8", "-d", tmp]
        deps = os.pathsep.join([str(android), str(args.zxing.resolve())])
        sp.run([*javac, "-classpath", deps, *sources], check=True, timeout=45)
        for name, body in STUBS.items():
            package, cls = name.rsplit(".", 1)
            path = tmp / package.replace(".", "/") / (cls + ".java")
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(f"package {package};\n{IMPORTS}\npublic {body.strip()}\n")
        cp = os.pathsep.join([t, str(args.json.resolve()), deps])
        sp.run([*javac, "-classpath", cp, checks, *sorted(tmp.rglob("*.java"))], check=True, timeout=45)
        sp.run(["java", "-Xmx160m", "-XX:ActiveProcessorCount=1", "-XX:+UseSerialGC", "-ea", "-cp", cp,
                "AndroidCallbacks"], cwd=tmp, check=True, timeout=40)


if __name__ == "__main__":
    main()
