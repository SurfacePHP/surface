// An accepted handoff can move the app to the background before UIKit
// replies. Keep its completion independent of any subsequent request.
static void surfaceOpenURL(NSURL *url, NSString *service, SurfaceCompletion done) {
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, [service stringByAppendingString:@" requires an active app"]); return;
    }
    NSString *unavailable = [service stringByAppendingString:@" unavailable"];
    if (!url) { done(nil, unavailable); return; }
    __block SurfaceCompletion pending = done;
    SurfaceCompletion finish = ^(id value, NSString *error) {
        SurfaceCompletion reply = pending;
        pending = nil;
        if (reply) reply(value, error);
    };
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 15 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        finish(nil, [service stringByAppendingString:@" handoff timed out"]);
    });
    @try {
        [UIApplication.sharedApplication openURL:url options:@{} completionHandler:^(BOOL ok) {
            dispatch_async(dispatch_get_main_queue(), ^{ finish(@(ok), nil); });
        }];
    } @catch (NSException *exception) {
        finish(nil, unavailable);
    }
}
