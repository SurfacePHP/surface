<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Bluetooth LE" width="100%"></a>
</p>

<p align="center"><strong>Find nearby Bluetooth devices and exchange bytes over GATT.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/ble"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/ble?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Ble.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add ble` in the project. With Composer:

```sh
composer require surfacephp/ble
```

Rebuild your Android app (API 33+).

The iOS development backend uses CoreBluetooth. Pass the peripheral UUID
from `scan()` into `connect()`. `connectedName()` uses the cached name;
writes require acknowledgement. Enable Bluetooth in Settings.
Set `SURFACE_APPLE_NSBluetoothAlwaysUsageDescription` to explain the reason
for access. `authorize()` has a 60-second deadline. `requestEnable()` opens
no dialog on iOS and rejects if Bluetooth is off. A connection attempt expires
after 15 seconds, including when `wait: false` returned early. Use `state()`
to confirm connection. Reconnect after a transfer timeout or backgrounding.

## Usage

After `authorize()` succeeds and Bluetooth is on, scan for five seconds:

```php
use Surface\Ble\Ble;

Ble::scan(seconds: 5)->then(function (array $devices): void {
    foreach ($devices as $device) {
        echo $device['name'] ?? 'Unnamed device', PHP_EOL;
    }
});
```

<details>
<summary>API notes and limitations</summary>

Foreground Bluetooth LE discovery and GATT characteristic I/O. Call authorize before scan or connect. scan returns unique addresses, names and RSSI. connect initiates one connection; poll state for progress. Leaving the foreground releases resources.

- `Ble::available()`
- `Ble::authorize()`
- `Ble::requestEnable()` after authorization: returns true if Bluetooth is on, otherwise prompts the user and returns their decision.
- `Ble::scan(int $seconds = 5)` returns `address`, `rssi`, `connectable` and nullable `name` (Android alias, advertised local name or cached name). Some devices do not broadcast names.
- `Ble::connect(string $address, bool $wait = false)` with `wait: true` resolves on GATT connection and fails on cancellation, connection error or 15-second timeout.
- `Ble::connectedName()` reads the standard GAP Device Name on the selected connection. Returns null if absent, unreadable or timed out after five seconds. Optional `companyId` and `service` in scan results identify advertising data, not necessarily the device model.
- `Ble::state()`
- `Ble::disconnect()`
- `Ble::read(string $service, string $characteristic)` resolves to a list of unsigned bytes.
- `Ble::write(string $service, string $characteristic, array $bytes)` takes up to 512 unsigned bytes and resolves to true on GATT acknowledgement. Requires a characteristic supporting write with response. Device and MTU limits may be smaller.

Use full UUIDs, connect with `wait: true`, then run one operation at a time.
For example, `Ble::read('00001800-0000-1000-8000-00805f9b34fb', '00002a00-0000-1000-8000-00805f9b34fb')`
reads the GAP name as bytes. Reconnect after a timeout; closing the link prevents
late Android callbacks from completing a later request.

</details>

## Migration to 1.0.0-rc.1

Rebuild the app or preview client. Permission and enable prompts on Android
now reject after 120 seconds. Handle denial (`false`) separately from an
unavailable adapter or interrupted scan (`NativePluginException`). Start a new
scan when the app returns to the foreground. The SDK's `tests/android-ble.php`
uses a virtual peripheral to check discovery, name lookup, binary I/O and
disconnect. Real radios and device-specific MTU limits need a hardware test.
For iOS, `tests/apple-callbacks.php --package ble` checks delayed connections,
repeated discovery callbacks, read and write errors and session cleanup
using a simulated peripheral.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Desktop uses btleplug (BlueZ with D-Bus development files on Linux, CoreBluetooth on macOS, WinRT on Windows). Allow Bluetooth access in system settings. On macOS build with NSBluetoothAlwaysUsageDescription. authorize/requestEnable report adapter power; they cannot switch it on. Scan before connecting. connect waits for service discovery, scan results can include cached devices and connectable is unknown. One operation at a time.
