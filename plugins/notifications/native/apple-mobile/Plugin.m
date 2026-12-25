#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#include "../apple-notifications.h"
#endif

SURFACE_APPLE_PLUGIN(notifications, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    showNotification(op, args, done);
#else
    done(nil, @"Local alert notifications unavailable on tvOS");
#endif
})
