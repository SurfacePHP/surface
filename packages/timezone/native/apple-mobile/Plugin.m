#import "SurfaceApplePlugin.h"

SURFACE_APPLE_PLUGIN(timezone, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    NSNumber *value = args[@"timestamp"];
    if (![op isEqualToString:@"current"] || ![value isKindOfClass:NSNumber.class] ||
        CFGetTypeID((__bridge CFTypeRef)value) == CFBooleanGetTypeID() ||
        value.doubleValue != value.longLongValue || value.longLongValue < -62135596800LL ||
        value.longLongValue > 253402300799LL) {
        done(nil, @"Expected current with Unix seconds");
        return;
    }
    NSTimeZone *zone = NSTimeZone.localTimeZone;
    NSDate *date = [NSDate dateWithTimeIntervalSince1970:value.doubleValue];
    done(@{@"id": zone.name, @"offsetSeconds": @([zone secondsFromGMTForDate:date])}, nil);
})
