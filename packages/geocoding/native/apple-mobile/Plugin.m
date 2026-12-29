#import "SurfaceApplePlugin.h"
#import <CoreLocation/CoreLocation.h>

static CLGeocoder *active;
static SurfaceCompletion pending;

static void finish(CLGeocoder *owner, NSArray *values, NSString *error) {
    if (!owner || active != owner) return;
    active = nil;
    SurfaceCompletion done = pending;
    pending = nil;
    if (owner.geocoding) [owner cancelGeocode];
    done(values, error);
}

SURFACE_APPLE_PLUGIN(geocoding, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    // A boxed C comparison serializes as a JSON number, not a boolean.
    if ([op isEqual:@"available"]) { done(CLGeocoder.class ? @YES : @NO, nil); return; }
    if ([op isEqual:@"cancel"]) {
        BOOL running = active != nil;
        finish(active, nil, @"cancelled");
        done(@(running), nil);
        return;
    }
    if (active) { done(nil, @"busy"); return; }
    BOOL search = [op isEqual:@"search"];
    NSInteger ms = [args[@"timeoutMs"] integerValue];
    NSString *text = args[@"address"];
    CLLocationCoordinate2D point = CLLocationCoordinate2DMake([args[@"latitude"] doubleValue], [args[@"longitude"] doubleValue]);
    if (ms < 500 || ms > 30000 || (search ? ![text isKindOfClass:NSString.class] || !text.length || text.length > 512
        : ![op isEqual:@"reverse"] || ![args[@"latitude"] isKindOfClass:NSNumber.class]
            || ![args[@"longitude"] isKindOfClass:NSNumber.class] || !CLLocationCoordinate2DIsValid(point))) {
        done(nil, @"invalid"); return;
    }
    NSLocale *locale = args[@"locale"] ? [NSLocale localeWithLocaleIdentifier:args[@"locale"]] : nil;
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        [NSNotificationCenter.defaultCenter addObserverForName:UIApplicationDidEnterBackgroundNotification
            object:nil queue:NSOperationQueue.mainQueue usingBlock:^(NSNotification *note) {
                finish(active, nil, @"cancelled");
            }];
    });
    active = [CLGeocoder new];
    __weak CLGeocoder *owner = active;
    pending = [done copy];
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, ms * NSEC_PER_MSEC), dispatch_get_main_queue(), ^{
        finish(owner, nil, @"timeout");
    });
    CLGeocodeCompletionHandler callback = ^(NSArray<CLPlacemark *> *places, NSError *error) {
        if (!owner || active != owner) return;
        if (error && !([error.domain isEqual:kCLErrorDomain] && error.code == kCLErrorGeocodeFoundNoResult)) {
            finish(owner, nil, @"unavailable"); return;
        }
        NSMutableArray *values = [NSMutableArray array];
        for (CLPlacemark *place in places) {
            if (!place.location) continue;
            CLLocationCoordinate2D p = place.location.coordinate;
            [values addObject:@{@"latitude": @(p.latitude), @"longitude": @(p.longitude),
                @"label": place.name ?: place.locality ?: @"", @"countryCode": place.ISOcountryCode ?: @""}];
            if (values.count == 5) break;
        }
        finish(owner, values, nil);
    };
    if (search) [active geocodeAddressString:text inRegion:nil preferredLocale:locale completionHandler:callback];
    else [active reverseGeocodeLocation:[[CLLocation alloc] initWithLatitude:point.latitude longitude:point.longitude]
                        preferredLocale:locale completionHandler:callback];
})
