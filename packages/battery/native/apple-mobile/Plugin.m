#import "SurfaceApplePlugin.h"

SURFACE_APPLE_PLUGIN(battery, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if (![op isEqualToString:@"status"]) { done(nil, @"Unknown battery operation"); return; }
    UIDevice *device = UIDevice.currentDevice;
    BOOL monitoring = device.batteryMonitoringEnabled;
    device.batteryMonitoringEnabled = YES;
    float level = device.batteryLevel;
    UIDeviceBatteryState state = device.batteryState;
    device.batteryMonitoringEnabled = monitoring;
    if (!(level >= 0 && level <= 1)) { done(nil, @"System battery unavailable"); return; }
    id charging = state == UIDeviceBatteryStateUnknown ? (id)NSNull.null
        : (state == UIDeviceBatteryStateCharging ? @YES : @NO);
    done(@{@"percent": @(lroundf(level * 100)), @"charging": charging}, nil);
})
