# surfacephp/sensors

Run `surface plugin add sensors` with the candidate catalog and rebuild for
Android or iOS. `available()` reports `accelerometer` and `gyroscope` separately.

```php
use Surface\Sensors\Sensors;

Sensors::read('accelerometer', timeoutMs: 2000)->then(
    static fn(array $v) => printf("%.3f %.3f %.3f\n", $v['x'], $v['y'], $v['z']),
    static fn(Throwable $e) => error_log($e->getMessage()),
);
```

Each call takes one sample in device axes. Acceleration includes gravity in
m/s² (positive Z when face up and stationary), angular velocity is in rad/s.
Timeout range: 100–10000 ms. Wait for completion before reading again.
`cancel()` returns whether a pending read was cancelled. The plugin releases
the sensor on completion, timeout, cancellation or backgrounding.
Handle `unavailable`, `busy`, `cancelled` and `timeout`. Simulators can lack
both sensors. Override `SURFACE_APPLE_NSMotionUsageDescription` when building
for iOS to describe your use.

`php packages/sensors/tests/api.php` uses simulated transport. The mobile
probe requests a sample only when the device reports the sensor present.
