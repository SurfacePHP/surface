#import <AppKit/AppKit.h>
#define PLUGIN_ID "haptics"
#include "abi.h"
#include "requests.h"

static NSDictionary *feedbackResult(NSString *operation) {
    if ([operation isEqualToString:@"vibrate"] || [operation isEqualToString:@"pattern"])
        return failure(@"Timed vibration is unsupported on macOS.");
    if (![operation isEqualToString:@"feedback"]) return failure(@"Unknown haptics operation.");
    id performer = NSHapticFeedbackManager.defaultPerformer;
    if (!performer) return success(@NO);
    [performer performFeedbackPattern:NSHapticFeedbackPatternGeneric
        performanceTime:NSHapticFeedbackPerformanceTimeNow];
    return success(@YES);
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        finish_request(token, feedbackResult(operation));
    });
}
