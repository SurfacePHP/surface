#import "SurfaceApplePlugin.h"
#import <StoreKit/StoreKit.h>

SURFACE_APPLE_PLUGIN(in_app_review, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if ([op isEqual:@"backend"]) { done(@"storekit", nil); return; }
    if ([op isEqual:@"request"]) {
        UIViewController *presenter = surface_apple_presenter();
        if (!presenter) { done(nil, @"unavailable"); return; }
        UIWindowScene *scene = presenter.view.window.windowScene;
        if (scene) [SKStoreReviewController requestReviewInScene:scene];
        else [SKStoreReviewController requestReview];
        done(@"requested", nil);
        return;
    }
    NSString *number = args[@"appleId"];
    if (![op isEqual:@"store"] || ![number isKindOfClass:NSString.class] ||
        ![number length] || number.length > 18 || [number hasPrefix:@"0"] ||
        [number rangeOfCharacterFromSet:[NSCharacterSet characterSetWithCharactersInString:@"0123456789"].invertedSet].location != NSNotFound) {
        done(nil, @"invalid"); return;
    }
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"https://apps.apple.com/app/id%@?action=write-review", number]];
    [UIApplication.sharedApplication openURL:url options:@{} completionHandler:^(BOOL opened) {
        if (opened) done(@YES, nil);
        else done(nil, @"unavailable");
    }];
})
