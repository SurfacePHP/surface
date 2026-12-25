#import "SurfaceApplePlugin.h"
#include "../apple-path.h"

SURFACE_APPLE_PLUGIN(network, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if (![op isEqualToString:@"status"]) { done(nil, @"Unknown network operation"); return; }
    [SurfacePathRequest status:done];
})
