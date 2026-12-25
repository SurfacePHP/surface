#import <CoreLocation/CoreLocation.h>
#import <TargetConditionals.h>
#import <dispatch/dispatch.h>
#include <math.h>

typedef void (^LocationReply)(id value, NSString *error);

@interface SurfaceLocation : NSObject <CLLocationManagerDelegate>
@property(nonatomic, strong) CLLocationManager *manager;
@property(nonatomic, copy) LocationReply pending;
@property(nonatomic) BOOL prompted, started;
@end
static SurfaceLocation *activeLocation;

@implementation SurfaceLocation
- (void)finish:(id)value error:(NSString *)error {
    if (self != activeLocation || !self.pending) return;
    LocationReply callback = self.pending;
    self.pending = nil;
#if TARGET_OS_IOS
    [NSNotificationCenter.defaultCenter removeObserver:self];
#endif
    self.manager.delegate = nil;
    [self.manager stopUpdatingLocation];
    self.manager = nil;
    activeLocation = nil;
    callback(value, error);
}
- (void)background:(NSNotification *)notification {
    [self finish:@NO error:nil];
}
- (void)locationManagerDidChangeAuthorization:(CLLocationManager *)manager {
    if (manager != self.manager || self != activeLocation) return;
    switch (manager.authorizationStatus) {
        case kCLAuthorizationStatusNotDetermined:
            if (!self.prompted) {
                self.prompted = YES;
                [manager requestWhenInUseAuthorization];
            }
            break;
        case kCLAuthorizationStatusAuthorizedAlways:
#if TARGET_OS_IOS
        case kCLAuthorizationStatusAuthorizedWhenInUse:
#endif
            if (!self.started) {
                self.started = YES;
                [manager requestLocation];
            }
            break;
        default: [self finish:@NO error:nil];
    }
}
- (void)locationManager:(CLLocationManager *)manager didUpdateLocations:(NSArray<CLLocation *> *)locations {
    if (manager != self.manager || self != activeLocation) return;
    CLLocation *fix = locations.lastObject;
    double lat = fix.coordinate.latitude, lon = fix.coordinate.longitude;
    double time = fix.timestamp.timeIntervalSince1970 * 1000;
    if (!fix || !isfinite(lat) || fabs(lat) > 90 || !isfinite(lon) || fabs(lon) > 180 ||
        !isfinite(fix.horizontalAccuracy) || fix.horizontalAccuracy < 0 ||
        !fix.timestamp || !isfinite(time) || time < 0 || time >= 0x1p63) {
        [self finish:nil error:@"No location fix"]; return;
    }
    [self finish:@{@"latitude":@(lat), @"longitude":@(lon), @"accuracy":@(fix.horizontalAccuracy),
                   @"timestamp":@(llround(time))} error:nil];
}
- (void)locationManager:(CLLocationManager *)manager didFailWithError:(NSError *)error {
    if (manager == self.manager) [self finish:nil error:@"Location unavailable"];
}
@end

static void currentLocation(NSString *op, LocationReply done) {
    if (![op isEqualToString:@"current"]) { done(nil, @"Unknown location operation"); return; }
#if TARGET_OS_IOS
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Location requires an active app"); return;
    }
#endif
    if (activeLocation) { done(nil, @"Location request already active"); return; }
    NSString *key = TARGET_OS_IOS ? @"NSLocationWhenInUseUsageDescription" : @"NSLocationUsageDescription";
    NSString *purpose = [NSBundle.mainBundle objectForInfoDictionaryKey:key];
    if (![purpose isKindOfClass:NSString.class] ||
        ![purpose stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
        done(nil, @"Missing location usage description"); return;
    }
    CLLocationManager *manager = [CLLocationManager new];
    if (!manager) { done(nil, @"Location unavailable"); return; }
    SurfaceLocation *request = activeLocation = [SurfaceLocation new];
    request.pending = done;
    request.manager = manager;
#if TARGET_OS_IOS
    [NSNotificationCenter.defaultCenter addObserver:request selector:@selector(background:)
        name:UIApplicationDidEnterBackgroundNotification object:nil];
    [NSNotificationCenter.defaultCenter addObserver:request selector:@selector(background:)
        name:UIApplicationWillTerminateNotification object:nil];
#endif
    manager.delegate = request;
    __weak SurfaceLocation *target = request;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 60 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [target finish:nil error:@"Location timed out"];
    });
}
