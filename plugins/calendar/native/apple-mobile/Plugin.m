#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <EventKitUI/EventKitUI.h>
#include <math.h>
#define SURFACE_PRESENTATION SurfaceCalendarSheet
#include "presentation.h"
#include "handoff.h"

@interface SurfaceCalendar : SurfaceCalendarSheet <EKEventEditViewDelegate>
@end

@implementation SurfaceCalendar
- (void)detach:(UIViewController *)controller {
    ((EKEventEditViewController *)controller).editViewDelegate = nil;
}
- (void)eventEditViewController:(EKEventEditViewController *)editor didCompleteWithAction:(EKEventEditViewAction)action {
    if (!editor || self.sheet != editor) return;
    [self finish:action == EKEventEditViewActionSaved ? @"saved" : @"unconfirmed" error:nil];
}
@end

static BOOL validDate(NSNumber *stamp) {
    if (![stamp isKindOfClass:NSNumber.class] || CFGetTypeID((__bridge CFTypeRef)stamp) == CFBooleanGetTypeID()) return NO;
    double seconds = stamp.doubleValue;
    return seconds >= -62135596800. && seconds <= 253402300799. && trunc(seconds) == seconds;
}

static void showCalendar(NSNumber *stamp, SurfaceCompletion done) {
    if (!validDate(stamp)) { done(nil, @"Invalid event timestamp"); return; }
    // calshow uses whole seconds relative to 2001-01-01T00:00:00Z.
    long long seconds = stamp.longLongValue - 978307200LL;
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"calshow:%lld", seconds]];
    surfaceOpenURL(url, @"Calendar", done);
}
#endif

SURFACE_APPLE_PLUGIN(calendar, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    if ([op isEqual:@"show"]) {
        showCalendar(args[@"timestamp"], done);
        return;
    }
    NSNumber *wait = args[@"waitForResult"];
    if (![op isEqualToString:@"add"] || ![args[@"title"] isKindOfClass:NSString.class] ||
        ![args[@"title"] stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length ||
        !validDate(args[@"start"]) || !validDate(args[@"end"]) ||
        [args[@"start"] doubleValue] >= [args[@"end"] doubleValue] ||
        ![args[@"location"] isKindOfClass:NSString.class] || ![args[@"description"] isKindOfClass:NSString.class] ||
        ![wait isKindOfClass:NSNumber.class] || CFGetTypeID((__bridge CFTypeRef)wait) != CFBooleanGetTypeID()) {
        done(nil, @"Invalid event"); return;
    }
    SurfaceCalendar *request = [SurfaceCalendar begin:done];
    if (!request) return;
    @try {
        // iOS 17's editor saves on behalf of the user without calendar read access.
        EKEventStore *store = [EKEventStore new];
        EKEvent *event = [EKEvent eventWithEventStore:store];
        if (!store || !event) { [request finish:nil error:@"Calendar unavailable"]; return; }
        event.title = args[@"title"];
        event.location = args[@"location"];
        event.notes = args[@"description"];
        event.startDate = [NSDate dateWithTimeIntervalSince1970:[args[@"start"] doubleValue]];
        event.endDate = [NSDate dateWithTimeIntervalSince1970:[args[@"end"] doubleValue]];
        EKEventEditViewController *editor = [EKEventEditViewController new];
        editor.eventStore = store;
        editor.event = event;
        editor.editViewDelegate = request;
        editor.modalInPresentation = YES;
        request.editing = YES;
        [request present:editor handoff:!wait.boolValue];
    } @catch (NSException *exception) {
        [request finish:nil error:@"Calendar UI unavailable"];
    }
#else
    done(nil, @"Calendar unavailable on tvOS");
#endif
})
