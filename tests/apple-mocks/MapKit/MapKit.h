#import <CoreLocation/CoreLocation.h>
static CLLocationCoordinate2D CLLocationCoordinate2DMake(double latitude, double longitude) {
    return (CLLocationCoordinate2D){latitude, longitude};
}
static BOOL CLLocationCoordinate2DIsValid(CLLocationCoordinate2D point) {
    return fabs(point.latitude) <= 90 && fabs(point.longitude) <= 180;
}
typedef struct { double latitudeDelta, longitudeDelta; } MKCoordinateSpan;
typedef struct { CLLocationCoordinate2D center; MKCoordinateSpan span; } MKCoordinateRegion;
static MKCoordinateSpan MKCoordinateSpanMake(double latitude, double longitude) {
    return (MKCoordinateSpan){latitude, longitude};
}
static MKCoordinateRegion MKCoordinateRegionMake(CLLocationCoordinate2D point, MKCoordinateSpan span) {
    return (MKCoordinateRegion){point, span};
}
#define MKLaunchOptionsDirectionsModeKey @"directions"
#define MKLaunchOptionsDirectionsModeDefault @"default"
@interface MKPlacemark : NSObject
@property(nonatomic) CLLocationCoordinate2D coordinate;
@end
@implementation MKPlacemark
- (instancetype)initWithCoordinate:(CLLocationCoordinate2D)coordinate {
    if ((self = [super init])) self.coordinate = coordinate;
    return self;
}
@end
@interface MKMapItem : NSObject
@property(nonatomic, strong) MKPlacemark *placemark;
@property(nonatomic, copy) NSString *name;
@property(nonatomic, copy) NSDictionary *options;
@end
static MKMapItem *openedMap;
static BOOL refuseMap, throwMap, missingMap;
@implementation MKMapItem
- (instancetype)initWithPlacemark:(MKPlacemark *)mark {
    if (missingMap) return nil;
    if ((self = [super init])) self.placemark = mark;
    return self;
}
- (BOOL)openInMapsWithLaunchOptions:(NSDictionary *)options {
    CHECK(currentQueue == mainQueue && self.placemark && CLLocationCoordinate2DIsValid(self.placemark.coordinate));
    if (throwMap) [NSException raise:@"Launch" format:@"Private location"];
    self.options = options;
    openedMap = self;
    return !refuseMap;
}
@end
@interface MKPointAnnotation : NSObject
@property(nonatomic) CLLocationCoordinate2D coordinate;
@property(nonatomic, copy) NSString *title;
@end
@implementation MKPointAnnotation
@end
@interface MKMapView : UIView
@property(nonatomic) MKCoordinateRegion region;
@property(nonatomic, strong) MKPointAnnotation *pin;
@end
@implementation MKMapView
- (instancetype)initWithFrame:(CGRect)frame {
    CHECK(currentQueue == mainQueue);
    if (throwMap) [NSException raise:@"View" format:@"Private location"];
    if (missingMap) return nil;
    if ((self = [super init])) self.bounds = frame;
    return self;
}
- (void)addAnnotation:(MKPointAnnotation *)pin {
    CHECK(!self.pin && pin && CLLocationCoordinate2DIsValid(pin.coordinate));
    self.pin = pin;
}
@end
