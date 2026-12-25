#import "SurfaceApplePlugin.h"
#include "../apple-location.h"

SURFACE_APPLE_PLUGIN(location, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    currentLocation(op, done);
})
