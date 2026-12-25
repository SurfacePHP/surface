#import "SurfaceApplePlugin.h"

SURFACE_APPLE_PLUGIN(clipboard, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Clipboard requires an active application");
        return;
    }
    @try {
        UIPasteboard *pasteboard = UIPasteboard.generalPasteboard;
        if (!pasteboard) { done(nil, @"Clipboard unavailable"); return; }
        if ([op isEqualToString:@"readText"]) {
            done(pasteboard.string, nil);
        } else if ([op isEqualToString:@"writeText"] && [args[@"text"] isKindOfClass:NSString.class]) {
            pasteboard.string = args[@"text"];
            done(@YES, nil);
        } else {
            done(nil, @"Invalid clipboard operation");
        }
    } @catch (NSException *exception) {
        done(nil, @"Clipboard unavailable");
    }
#else
    done(nil, @"Clipboard is unavailable on tvOS");
#endif
})
