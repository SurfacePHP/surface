#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#include "../apple-permissions.h"
#endif

SURFACE_APPLE_PLUGIN(permissions, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    surfacePermission(op, args, done);
#else
    done(nil, @"Permission requests are unavailable on tvOS");
#endif
})
