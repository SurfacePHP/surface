#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#include "../apple-auth.h"
#endif

SURFACE_APPLE_PLUGIN(biometrics, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    authenticateBiometrics(op, args, done);
#else
    if ([op isEqualToString:@"isAvailable"]) done(@NO, nil);
    else done(nil, @"Biometrics unavailable on tvOS");
#endif
})
