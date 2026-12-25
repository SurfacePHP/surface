typedef struct { double latitude, longitude; } CLLocationCoordinate2D;
typedef enum {
    kCLAuthorizationStatusNotDetermined, kCLAuthorizationStatusRestricted, kCLAuthorizationStatusDenied,
    kCLAuthorizationStatusAuthorizedAlways, kCLAuthorizationStatusAuthorizedWhenInUse
} CLAuthorizationStatus;
@class CLLocationManager;
@interface CLLocation : NSObject
@property(nonatomic) CLLocationCoordinate2D coordinate;
@property(nonatomic) double horizontalAccuracy;
@property(nonatomic, strong) NSDate *timestamp;
@end
@implementation CLLocation
@end
@protocol CLLocationManagerDelegate
@optional
- (void)locationManagerDidChangeAuthorization:(CLLocationManager *)manager;
- (void)locationManager:(CLLocationManager *)manager didUpdateLocations:(NSArray<CLLocation *> *)locations;
- (void)locationManager:(CLLocationManager *)manager didFailWithError:(NSError *)error;
@end
@interface CLLocationManager : NSObject
@property(nonatomic, weak) id<CLLocationManagerDelegate> delegate;
@property(nonatomic) CLAuthorizationStatus authorizationStatus;
@property(nonatomic) unsigned prompts, requests, stops;
@end
static CLLocationManager *latest;
static CLAuthorizationStatus locationStatus;
@implementation CLLocationManager
+ (CLAuthorizationStatus)authorizationStatus { return locationStatus; }
- (instancetype)init {
    if ((self = [super init])) { latest = self; self.authorizationStatus = locationStatus; }
    return self;
}
- (void)requestWhenInUseAuthorization { ++self.prompts; }
- (void)requestLocation { ++self.requests; }
- (void)stopUpdatingLocation { ++self.stops; }
@end
