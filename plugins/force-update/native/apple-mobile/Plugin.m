#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#include "handoff.h"

// Reject numeric prefixes, non-ASCII digits and values outside PHP's int range.
static NSInteger buildNumber(NSString *value) {
    if (![value isKindOfClass:NSString.class] || !value.length || value.length > 19) return 0;
    NSInteger number = value.integerValue;
    return number > 0 && [@(number).stringValue isEqual:value] ? number : 0;
}
#endif

SURFACE_APPLE_PLUGIN(force_update, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    NSBundle *bundle = NSBundle.mainBundle;
    if ([op isEqualToString:@"check"]) {
        NSInteger build = buildNumber([bundle objectForInfoDictionaryKey:@"CFBundleVersion"]);
        NSNumber *minimum = args[@"minimum"];
        if (!build || ![minimum isKindOfClass:NSNumber.class] ||
            CFGetTypeID((__bridge CFTypeRef)minimum) == CFBooleanGetTypeID() ||
            minimum.integerValue < 1 || ![minimum isEqualToNumber:@(minimum.integerValue)]) {
            done(nil, @"Expected positive integer build numbers"); return;
        }
        BOOL required = build < minimum.integerValue;
        done(@{@"installed":@(build), @"minimum":minimum, @"required":@(required)}, nil);
        return;
    }
    if (![op isEqualToString:@"openStore"]) { done(nil, @"Unknown update operation"); return; }
    NSString *store = [bundle objectForInfoDictionaryKey:@"SurfaceAppStoreID"];
    if (!buildNumber(store)) {
        done(nil, @"Configure SurfaceAppStoreID with the numeric App Store ID"); return;
    }
    NSURL *url = [NSURL URLWithString:[@"https://apps.apple.com/app/id" stringByAppendingString:store]];
    surfaceOpenURL(url, @"App Store", done);
#else
    done(nil, @"Force Update unavailable on tvOS");
#endif
})
