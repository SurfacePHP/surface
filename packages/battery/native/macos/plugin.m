#define PLUGIN_ID "battery"
#include "abi.h"
#import <IOKit/ps/IOPowerSources.h>
#import <IOKit/ps/IOPSKeys.h>

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    if (![operation isEqual:@"status"]) return failure(@"Unknown battery operation");
    CFTypeRef info = IOPSCopyPowerSourcesInfo();
    if (!info) return failure(@"Cannot read power sources");
    NSArray *sources = CFBridgingRelease(IOPSCopyPowerSourcesList(info));
    NSDictionary *result = failure(@"System battery unavailable");
    for (id source in sources) {
        NSDictionary *row = (__bridge NSDictionary *)IOPSGetPowerSourceDescription(info, (__bridge CFTypeRef)source);
        if (![row[@kIOPSTypeKey] isEqual:@kIOPSInternalBatteryType]) continue;
        NSNumber *level = row[@kIOPSCurrentCapacityKey];
        NSNumber *maximum = row[@kIOPSMaxCapacityKey];
        if (!level || maximum.doubleValue <= 0 || level.doubleValue < 0 || level.doubleValue > maximum.doubleValue) continue;
        result = success(@{@"percent": @(lround(100 * level.doubleValue / maximum.doubleValue)),
                           @"charging": row[@kIOPSIsChargingKey] ?: NSNull.null});
        break;
    }
    CFRelease(info);
    return result;
}
