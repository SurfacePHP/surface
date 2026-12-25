#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <MapKit/MapKit.h>
#include <math.h>
#define SURFACE_PRESENTATION SurfaceMapSheet
#include "presentation.h"
#include "handoff.h"

@interface SurfaceMapRequest : SurfaceMapSheet <UIAdaptivePresentationControllerDelegate>
@end
@implementation SurfaceMapRequest
- (void)interrupt:(BOOL)timeout {
    // Opening has a deadline. An already visible map can stay open for as
    // long as needed; backgrounding and Done still release the view.
    if (!timeout || self.reply) [super interrupt:timeout];
}
- (void)presentationControllerDidDismiss:(UIPresentationController *)presentationController {
    if (presentationController.presentedViewController == self.sheet) [self finish:@NO error:nil];
}
- (void)detach:(UIViewController *)controller {
    controller.presentationController.delegate = nil;
}
@end

@interface SurfaceMap : UIViewController
@property(nonatomic, weak) SurfaceMapRequest *request;
@end
@implementation SurfaceMap
- (void)closeMap { [self.request finish:@NO error:nil]; }
@end

static BOOL mapNumber(NSNumber *value) {
    return [value isKindOfClass:NSNumber.class] && CFGetTypeID((__bridge CFTypeRef)value) != CFBooleanGetTypeID()
        && isfinite(value.doubleValue);
}

static void presentMap(CLLocationCoordinate2D point, NSString *label, double zoom, SurfaceCompletion done) {
    SurfaceMapRequest *request = [SurfaceMapRequest begin:done];
    if (!request) return;
    request.cancelled = @NO;
    @try {
        CGRect frame = request.host.view.bounds;
        if (CGRectIsEmpty(frame)) { [request finish:nil error:@"Map unavailable"]; return; }
        SurfaceMap *page = [SurfaceMap new];
        page.request = request;
        page.title = label;
        page.navigationItem.rightBarButtonItem = [[UIBarButtonItem alloc]
            initWithBarButtonSystemItem:UIBarButtonSystemItemDone target:page action:@selector(closeMap)];
        MKMapView *map = [[MKMapView alloc] initWithFrame:frame];
        MKPointAnnotation *pin = [MKPointAnnotation new];
        if (!map || !pin || !page.navigationItem.rightBarButtonItem) {
            [request finish:nil error:@"Map unavailable"]; return;
        }
        page.view = map;
        pin.coordinate = point;
        pin.title = label;
        [map addAnnotation:pin];
        double span = MIN(179, 360 * CGRectGetWidth(map.bounds) / (256 * exp2(zoom)));
        map.region = MKCoordinateRegionMake(point, MKCoordinateSpanMake(span, span));
        UINavigationController *nav = [[UINavigationController alloc] initWithRootViewController:page];
        nav.presentationController.delegate = request;
        [request present:nav handoff:YES];
    } @catch (NSException *exception) {
        [request finish:nil error:@"Map unavailable"];
    }
}
#endif

SURFACE_APPLE_PLUGIN(native_maps, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    if ([op isEqual:@"search"]) {
        NSString *query = args[@"query"];
        if (![query isKindOfClass:NSString.class] ||
            ![query stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length ||
            [query rangeOfString:@"\0"].location != NSNotFound) { done(nil, @"Invalid map query"); return; }
        // Encode the query as one value, including literal '+' in addresses.
        NSCharacterSet *safe = [NSCharacterSet characterSetWithCharactersInString:
            @"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~"];
        NSString *escaped = [query stringByAddingPercentEncodingWithAllowedCharacters:safe];
        NSURL *url = escaped ? [NSURL URLWithString:[@"https://maps.apple.com/?q=" stringByAppendingString:escaped]] : nil;
        surfaceOpenURL(url, @"Maps", done);
        return;
    }
    BOOL directions = [op isEqual:@"directions"], embedded = [op isEqual:@"open"];
    if (!directions && !embedded && ![op isEqual:@"show"]) { done(nil, @"Unknown map operation"); return; }
    NSString *label = args[@"label"] ?: @"";
    if (!mapNumber(args[@"latitude"]) || !mapNumber(args[@"longitude"]) ||
        ![label isKindOfClass:NSString.class] || [label rangeOfString:@"\0"].location != NSNotFound) {
        done(nil, @"Invalid map arguments"); return;
    }
    CLLocationCoordinate2D point = CLLocationCoordinate2DMake([args[@"latitude"] doubleValue], [args[@"longitude"] doubleValue]);
    if (!CLLocationCoordinate2DIsValid(point)) { done(nil, @"Invalid coordinates"); return; }
    if (embedded) {
        NSNumber *zoom = args[@"zoom"];
        if (fabs(point.latitude) > 85.05112878 || !mapNumber(zoom) || zoom.doubleValue < 2 ||
            zoom.doubleValue > 19 || zoom.doubleValue != zoom.integerValue) {
            done(nil, @"Invalid map coordinates or zoom"); return;
        }
        presentMap(point, label, zoom.doubleValue, done);
        return;
    }
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Maps requires an active app"); return;
    }
    @try {
        MKMapItem *item = [[MKMapItem alloc] initWithPlacemark:[[MKPlacemark alloc] initWithCoordinate:point]];
        if (!item) { done(nil, @"Maps unavailable"); return; }
        item.name = label;
        NSDictionary *options = directions ? @{MKLaunchOptionsDirectionsModeKey:MKLaunchOptionsDirectionsModeDefault} : @{};
        done(@([item openInMapsWithLaunchOptions:options]), nil);
    } @catch (NSException *exception) { done(nil, @"Maps unavailable"); }
#else
    done(nil, @"Maps unavailable on tvOS");
#endif
})
