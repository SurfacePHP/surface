#import "SurfaceApplePlugin.h"
#define SURFACE_MOBILE_KEYCHAIN 1
#include "../apple-keychain.h"

SURFACE_APPLE_PLUGIN(secure_storage, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    // Preserve the original service and the app's signed access group.
    keychain(op, args, @"SurfacePHP.secure_storage", done);
})
