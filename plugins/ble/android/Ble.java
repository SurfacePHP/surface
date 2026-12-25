package dev.surfacephp.plugins.ble;

import android.app.Activity;
import android.content.Intent;
import dev.surfacephp.app.SurfacePlugin;
import java.util.function.Consumer;
import org.json.JSONException;
import org.json.JSONObject;
import android.bluetooth.*;
import android.bluetooth.le.*;
import android.os.Handler;
import android.os.Looper;
import android.content.pm.PackageManager;
import android.Manifest;
import java.util.LinkedHashMap;
import java.util.Locale;
import java.util.UUID;
import java.nio.charset.StandardCharsets;
import org.json.JSONArray;

public final class Ble implements SurfacePlugin {
    private static void reply(Consumer<JSONObject> done, Object value, String error) {
        try {
            JSONObject response = new JSONObject().put("ok", error == null);
            if (error != null) response.put("error", error);
            else response.put("value", value == null ? JSONObject.NULL : value);
            done.accept(response);
        } catch (JSONException invalid) {
            throw new IllegalStateException(invalid);
        }
    }

    @Override
    public void call(Activity a, String op, JSONObject p, Consumer<JSONObject> done) {
        try {
            BluetoothAdapter adapter = a.getSystemService(BluetoothManager.class).getAdapter();
            if ("available".equals(op)) {
                reply(done, adapter != null && a.getPackageManager().hasSystemFeature(PackageManager.FEATURE_BLUETOOTH_LE), null);
                return;
            }
            if ("state".equals(op)) {
                reply(done, state, null);
                return;
            }
            if (adapter == null) throw new IllegalStateException("Bluetooth unavailable");
            if ("authorize".equals(op)) {
                if (permission != null || enable != null) throw new IllegalStateException("Permission request pending");
                if (a.checkSelfPermission(Manifest.permission.BLUETOOTH_SCAN) == PackageManager.PERMISSION_GRANTED
                        && a.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) == PackageManager.PERMISSION_GRANTED) {
                    reply(done, true, null);
                    return;
                }
                int code = permissionCode = 0x7600 | (++serial & 0xff);
                permission = done;
                ui.postDelayed(promptTimeout, 120_000);
                try {
                    a.requestPermissions(new String[]{Manifest.permission.BLUETOOTH_SCAN, Manifest.permission.BLUETOOTH_CONNECT}, code);
                } catch (RuntimeException failure) {
                    finishPrompt(false, "Cannot request Bluetooth permissions");
                }
            } else if ("requestEnable".equals(op)) {
                if (enable != null || permission != null) throw new IllegalStateException("Enable request pending");
                if (adapter.isEnabled()) {
                    reply(done, true, null);
                    return;
                }
                enableCode = 0x7700 | (++serial & 0xff);
                enable = done;
                ui.postDelayed(promptTimeout, 120_000);
                try {
                    a.startActivityForResult(new Intent(BluetoothAdapter.ACTION_REQUEST_ENABLE), enableCode);
                } catch (RuntimeException failure) {
                    finishPrompt(false, "Cannot open Bluetooth settings");
                }
            } else if ("scan".equals(op)) {
                if (!(p.opt("seconds") instanceof Integer)) throw new IllegalArgumentException("Invalid duration");
                int seconds = p.getInt("seconds");
                if (seconds < 1 || seconds > 30 || scan != null) throw new IllegalStateException("Invalid duration or busy");
                BluetoothLeScanner scanner = adapter.getBluetoothLeScanner();
                if (scanner == null) throw new IllegalStateException("Bluetooth disabled");
                Discovery current = new Discovery(scanner, done);
                ScanSettings settings = new ScanSettings.Builder()
                    .setScanMode(ScanSettings.SCAN_MODE_LOW_LATENCY).build();
                scanner.startScan(null, settings, current);
                scan = current;
                ui.postDelayed(current.timeout, seconds * 1000L);
            } else if ("connect".equals(op)) {
                if (!(p.opt("address") instanceof String) || (p.has("wait") && !(p.opt("wait") instanceof Boolean)))
                    throw new IllegalArgumentException("Invalid connection arguments");
                BluetoothDevice device = adapter.getRemoteDevice(p.getString("address").toUpperCase(Locale.ROOT));
                close();
                gatt = device.connectGatt(a.getApplicationContext(), false, new BluetoothGattCallback() {
                    @Override public void onConnectionStateChange(BluetoothGatt client, int status, int next) {
                        ui.post(() -> {
                            if (client != gatt) return;
                            if (status != BluetoothGatt.GATT_SUCCESS || next == BluetoothProfile.STATE_DISCONNECTED) {
                                completeConnection(status == 0 ? "Disconnected" : "GATT error " + status);
                                close();
                            } else if (next == BluetoothProfile.STATE_CONNECTED) {
                                state = "connected";
                                completeConnection(null);
                            }
                        });
                    }

                    @Override public void onServicesDiscovered(BluetoothGatt client, int status) {
                        ui.post(() -> {
                            if (client != gatt || reading == null) return;
                            if (status != BluetoothGatt.GATT_SUCCESS) finishIo(null, "Discovery failed: " + status);
                            else startIo();
                        });
                    }

                    @Override public void onCharacteristicRead(BluetoothGatt client, BluetoothGattCharacteristic field,
                                                                byte[] value, int status) {
                        ui.post(() -> {
                            if (client != gatt || field != active || writing != null) return;
                            if (status != BluetoothGatt.GATT_SUCCESS || value == null) {
                                finishIo(null, "GATT read failed: " + status);
                            } else if (nameOnly) {
                                finishIo(cleanName(new String(value, StandardCharsets.UTF_8)), null);
                            } else {
                                JSONArray bytes = new JSONArray();
                                for (byte b : value) bytes.put(b & 255);
                                finishIo(bytes, null);
                            }
                        });
                    }

                    @Override public void onCharacteristicWrite(BluetoothGatt client, BluetoothGattCharacteristic field,
                                                                int status) {
                        ui.post(() -> {
                            if (client == gatt && field == active && writing != null)
                                finishIo(true, status == BluetoothGatt.GATT_SUCCESS ? null : "GATT write failed: " + status);
                        });
                    }
                }, BluetoothDevice.TRANSPORT_LE);
                if (gatt == null) throw new IllegalStateException("GATT unavailable");
                state = "connecting";
                if (p.optBoolean("wait", false)) {
                    connecting = done;
                    ui.postDelayed(connectionTimeout, 15_000);
                } else {
                    reply(done, true, null);
                }
            } else if ("connectedName".equals(op) || "read".equals(op) || "write".equals(op)) {
                if (!"connected".equals(state)) throw new IllegalStateException("Disconnected");
                if (reading != null) throw new IllegalStateException("GATT operation pending");
                nameOnly = "connectedName".equals(op);
                service = nameOnly ? GAP : uuid(p.get("service"));
                characteristic = nameOnly ? DEVICE_NAME : uuid(p.get("characteristic"));
                writing = null;
                if ("write".equals(op)) {
                    JSONArray bytes = p.getJSONArray("bytes");
                    if (bytes.length() > 512) throw new IllegalArgumentException("GATT payload exceeds 512 bytes");
                    byte[] data = new byte[bytes.length()];
                    for (int i = 0; i < data.length; i++) {
                        Object b = bytes.get(i);
                        if (!(b instanceof Integer) || (int)b < 0 || (int)b > 255)
                            throw new IllegalArgumentException("Expected unsigned bytes");
                        data[i] = (byte)(int)b;
                    }
                    writing = data;
                }
                boolean cached = !gatt.getServices().isEmpty();
                if (!cached && !gatt.discoverServices()) {
                    reply(done, null, nameOnly ? null : "Cannot discover services");
                    return;
                }
                reading = done;
                ui.postDelayed(ioTimeout, nameOnly ? 5_000 : 15_000);
                if (cached) startIo();
            } else if ("disconnect".equals(op)) {
                close();
                reply(done, true, null);
            } else throw new IllegalArgumentException("Unknown operation");
        } catch (Exception error) {
            reply(done, null, error.toString());
        }
    }
    private static int serial;
    private int permissionCode, enableCode;
    private Consumer<JSONObject> enable;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Runnable promptTimeout = () -> finishPrompt(false, "Bluetooth request timed out");
    private final Runnable connectionTimeout = () -> {
        completeConnection("Connection timed out");
        close();
    };
    private final Runnable ioTimeout = () -> {
        finishIo(null, "GATT operation timed out");
        close();
    };
    private Consumer<JSONObject> permission;
    private Discovery scan;
    private BluetoothGatt gatt;
    private Consumer<JSONObject> connecting;
    private Consumer<JSONObject> reading;
    private static final UUID GAP = UUID.fromString("00001800-0000-1000-8000-00805f9b34fb");
    private static final UUID DEVICE_NAME = UUID.fromString("00002a00-0000-1000-8000-00805f9b34fb");
    private String state = "disconnected";

    @Override public void onActivityResult(int code, int result, Intent data) {
        if (code != enableCode || enable == null) return;
        finishPrompt(result == Activity.RESULT_OK, null);
    }

    @Override public void onRequestPermissionsResult(int code, String[] permissions, int[] grants) {
        if (code != permissionCode || permission == null) return;
        finishPrompt(permissions.length == 2 && Manifest.permission.BLUETOOTH_SCAN.equals(permissions[0])
            && Manifest.permission.BLUETOOTH_CONNECT.equals(permissions[1])
            && grants.length == 2 && grants[0] == 0 && grants[1] == 0, null);
    }

    private void finishPrompt(boolean accepted, String error) {
        Consumer<JSONObject> done = permission != null ? permission : enable;
        ui.removeCallbacks(promptTimeout);
        permission = null;
        enable = null;
        if (done != null) reply(done, accepted, error);
    }

    private static String cleanName(String value) {
        if (value == null) return null;
        String name = value.replaceAll("[\\p{Cc}\\p{Cf}]", "").trim();
        if (name.isEmpty() || name.matches("(?i)[0-9a-f]{2}([:-]?[0-9a-f]{2}){5}")) return null;
        return name;
    }

    private final class Discovery extends ScanCallback {
        final LinkedHashMap<String, JSONObject> devices = new LinkedHashMap<>();
        final LinkedHashMap<String, BluetoothDevice> sources = new LinkedHashMap<>();
        final BluetoothLeScanner scanner;
        final Consumer<JSONObject> done;
        final Runnable timeout = () -> finish(null);

        Discovery(BluetoothLeScanner scanner, Consumer<JSONObject> done) {
            this.scanner = scanner;
            this.done = done;
        }

        @Override public void onScanResult(int type, ScanResult result) {
            if (scan != this) return;
            try {
                BluetoothDevice device = result.getDevice();
                String address = device.getAddress();
                JSONObject entry = devices.get(address);
                if (entry == null) {
                    if (devices.size() >= 100) return;
                    entry = new JSONObject().put("address", address);
                    devices.put(address, entry);
                    sources.put(address, device);
                }
                ScanRecord record = result.getScanRecord();
                String advertised = record == null ? null : cleanName(record.getDeviceName());
                // A later advertisement may omit the name from an earlier scan response.
                if (advertised != null) entry.put("name", advertised);
                if (record != null) {
                    android.util.SparseArray<byte[]> data = record.getManufacturerSpecificData();
                    if (data != null && data.size() > 0) entry.put("companyId", data.keyAt(0));
                    if (record.getServiceUuids() != null && !record.getServiceUuids().isEmpty())
                        entry.put("service", record.getServiceUuids().get(0).toString());
                }
                entry.put("rssi", result.getRssi()).put("connectable", result.isConnectable());
            } catch (Exception e) {
                finish(e.toString());
            }
        }

        @Override public void onScanFailed(int code) { finish("BLE scan failed: " + code); }

        void finish(String error) {
            if (scan != this) return;
            scan = null;
            ui.removeCallbacks(timeout);
            try {
                scanner.stopScan(this);
                if (error == null) {
                    for (JSONObject entry : devices.values()) {
                        BluetoothDevice device = sources.get(entry.getString("address"));
                        String alias = cleanName(device.getAlias());
                        String cached = cleanName(device.getName());
                        if (alias != null && !alias.equals(cached)) entry.put("name", alias);
                        else if (!entry.has("name")) entry.put("name", cached == null ? JSONObject.NULL : cached);
                    }
                }
            } catch (Exception e) { error = e.toString(); }
            reply(done, new JSONArray(devices.values()), error);
        }
    }

    private UUID service, characteristic;
    private BluetoothGattCharacteristic active;
    private byte[] writing;
    private boolean nameOnly;

    private static UUID uuid(Object value) {
        if (!(value instanceof String)) throw new IllegalArgumentException("Expected UUID");
        UUID id = UUID.fromString((String)value);
        if (!id.toString().equalsIgnoreCase((String)value)) throw new IllegalArgumentException("Expected full UUID");
        return id;
    }

    private void startIo() {
        try {
            BluetoothGattService target = gatt.getService(service);
            active = target == null ? null : target.getCharacteristic(characteristic);
            if (active == null) {
                finishIo(null, "GATT characteristic not found");
            } else if (writing == null) {
                if ((active.getProperties() & BluetoothGattCharacteristic.PROPERTY_READ) == 0
                        || !gatt.readCharacteristic(active)) finishIo(null, "Cannot read characteristic");
            } else if ((active.getProperties() & BluetoothGattCharacteristic.PROPERTY_WRITE) == 0
                    || gatt.writeCharacteristic(active, writing, BluetoothGattCharacteristic.WRITE_TYPE_DEFAULT)
                        != BluetoothStatusCodes.SUCCESS) {
                finishIo(null, "Cannot write characteristic with response");
            }
        } catch (RuntimeException error) {
            finishIo(null, error.toString());
        }
    }

    private void finishIo(Object result, String error) {
        ui.removeCallbacks(ioTimeout);
        Consumer<JSONObject> done = reading;
        reading = null;
        active = null;
        writing = null;
        if (done != null) reply(done, result, nameOnly ? null : error);
    }

    private void completeConnection(String error) {
        ui.removeCallbacks(connectionTimeout);
        Consumer<JSONObject> done = connecting;
        connecting = null;
        if (done != null) reply(done, true, error);
    }

    private void close() {
        completeConnection("Connection cancelled");
        if (reading != null) {
            nameOnly = false;
            finishIo(null, "Disconnected");
        }
        BluetoothGatt client = gatt;
        gatt = null;
        state = "disconnected";
        if (client != null) {
            try { client.close(); } catch (RuntimeException ignored) {}
        }
    }

    @Override public void onHostStopped() {
        if (scan != null) scan.finish("Scan interrupted");
        close();
    }

    @Override public void onHostDestroyed() {
        finishPrompt(false, "Bluetooth host destroyed");
        onHostStopped();
    }
}
