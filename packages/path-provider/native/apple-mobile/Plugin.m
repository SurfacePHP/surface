#import "SurfaceApplePlugin.h"

SURFACE_APPLE_PLUGIN(path_provider, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if (![op isEqualToString:@"directories"]) { done(nil, @"Unknown directories operation"); return; }
    NSFileManager *manager = NSFileManager.defaultManager;
    NSURL *cache = [manager URLForDirectory:NSCachesDirectory inDomain:NSUserDomainMask
                         appropriateForURL:nil create:YES error:NULL];
    NSString *temporary = NSTemporaryDirectory();
    const char *root = getenv("SURFACE_DATA_DIR");
    NSString *data = root ? [NSString stringWithUTF8String:root] : nil;
    if (!data.length || !cache.path.length || !temporary.length) {
        done(nil, @"Application directories unavailable");
        return;
    }
    done(@{@"data": data, @"cache": cache.path, @"temporary": temporary}, nil);
})
