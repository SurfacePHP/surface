// Copied into each UI plugin. Use a plugin-specific Objective-C class name:
// several independent packages can be linked into the same application.
#import <dispatch/dispatch.h>
#import <objc/runtime.h>

@interface SURFACE_PRESENTATION : NSObject
@property(nonatomic, weak) UIViewController *host, *sheet;
@property(nonatomic, copy) SurfaceCompletion reply;
@property(nonatomic, strong) id cancelled;
@property(nonatomic) BOOL editing;
+ (instancetype)begin:(SurfaceCompletion)complete;
- (BOOL)current;
- (void)present:(UIViewController *)controller handoff:(BOOL)handoff;
- (void)detach:(UIViewController *)controller;
- (void)closeSheet;
- (void)finish:(id)value error:(NSString *)error;
@end

static SURFACE_PRESENTATION *presentationOwner;
static char presentationKey;

@implementation SURFACE_PRESENTATION
- (BOOL)current { return presentationOwner == self; }

- (void)respond:(id)value error:(NSString *)error {
    SurfaceCompletion complete = self.reply;
    self.reply = nil;
    if (complete) complete(value, error);
}

- (void)detach:(UIViewController *)controller {}

- (void)closeSheet {
    UIViewController *controller = self.sheet;
    if (!controller || objc_getAssociatedObject(controller, &presentationKey) != self) return;
    self.sheet = nil;
    [self detach:controller];
    if (controller.presentingViewController && !controller.isBeingDismissed)
        [controller dismissViewControllerAnimated:NO completion:nil];
    objc_setAssociatedObject(controller, &presentationKey, nil, OBJC_ASSOCIATION_RETAIN_NONATOMIC);
}

- (void)finish:(id)value error:(NSString *)error {
    if (!self.current) {
        // An expired editor can still finish its own draft.
        if (self.editing) [self closeSheet];
        return;
    }
    [NSNotificationCenter.defaultCenter removeObserver:self];
    SurfaceCompletion complete = self.reply;
    self.reply = nil;
    [self closeSheet];
    presentationOwner = nil;
    if (complete) complete(value, error);
}

- (void)interrupt:(BOOL)timeout {
    if (!self.current) return;
    if (self.editing && self.sheet.presentingViewController) {
        // Keep a draft editable after the client stops waiting. The displayed
        // controller owns its delegate, which holds only a weak reference back.
        [NSNotificationCenter.defaultCenter removeObserver:self];
        SurfaceCompletion complete = self.reply;
        self.reply = nil;
        presentationOwner = nil;
        if (complete) complete(timeout ? nil : @"unconfirmed",
                               timeout ? @"Editor timed out; save unconfirmed" : nil);
    } else {
        [self finish:timeout ? nil : self.cancelled error:timeout ? @"Operation timed out" : nil];
    }
}

- (void)interrupted:(NSNotification *)note { [self interrupt:NO]; }

+ (instancetype)begin:(SurfaceCompletion)complete {
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        complete(nil, @"This operation requires an active app"); return nil;
    }
    if (presentationOwner) { complete(nil, @"System UI is busy"); return nil; }
    UIViewController *host = surface_apple_presenter();
    if (!host) { complete(nil, @"System UI unavailable"); return nil; }
    SURFACE_PRESENTATION *request = presentationOwner = [self new];
    request.host = host;
    request.reply = complete;
    for (NSString *name in @[UIApplicationDidEnterBackgroundNotification, UIApplicationWillTerminateNotification])
        [NSNotificationCenter.defaultCenter addObserver:request selector:@selector(interrupted:) name:name object:nil];
    __weak SURFACE_PRESENTATION *owner = request;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 240 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [owner interrupt:YES];
    });
    return request;
}

- (void)present:(UIViewController *)controller handoff:(BOOL)handoff {
    if (!self.current) return;
    UIViewController *host = self.host;
    if (!controller || !host || host != surface_apple_presenter() ||
        UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        [self finish:nil error:@"System UI unavailable"]; return;
    }
    self.sheet = controller;
    objc_setAssociatedObject(controller, &presentationKey, self, OBJC_ASSOCIATION_RETAIN_NONATOMIC);
    __weak SURFACE_PRESENTATION *owner = self;
    @try {
        [host presentViewController:controller animated:YES completion:^{
            if (handoff && owner.current && owner.sheet.presentingViewController) [owner respond:@YES error:nil];
        }];
        // UIKit may refuse without throwing or calling its completion.
        dispatch_async(dispatch_get_main_queue(), ^{
            if (owner.current && owner.sheet == controller && !controller.presentingViewController &&
                host.presentedViewController != controller) [owner finish:nil error:@"System UI unavailable"];
        });
    } @catch (NSException *exception) {
        [self finish:nil error:@"System UI unavailable"];
    }
}
@end
#undef SURFACE_PRESENTATION
