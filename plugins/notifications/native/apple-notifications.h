#import <TargetConditionals.h>
#import <UserNotifications/UserNotifications.h>
#import <dispatch/dispatch.h>

typedef void (^NotificationReply)(id, NSString *);

// Authorization and submission can complete on different queues. Serialize
// both transitions with cancellation; never submit after a late grant.
@interface SurfaceLocalNotification : NSObject
@property(nonatomic, copy) NotificationReply reply;
@property(nonatomic) BOOL submitted;
@end
static NSMutableSet<SurfaceLocalNotification *> *liveNotifications;

@implementation SurfaceLocalNotification
- (void)finish:(id)value error:(NSString *)error {
    NotificationReply done = self.reply;
    if (!done) return;
    self.reply = nil;
    [liveNotifications removeObject:self];
    done(value, error);
}
- (void)post:(UNUserNotificationCenter *)center title:(NSString *)title body:(NSString *)body {
    __weak SurfaceLocalNotification *target = self;
    @try {
        [center requestAuthorizationWithOptions:UNAuthorizationOptionAlert | UNAuthorizationOptionSound
            completionHandler:^(BOOL granted, NSError *error) {
                dispatch_async(dispatch_get_main_queue(), ^{
                    SurfaceLocalNotification *request = target;
                    if (!request.reply || request.submitted) return;
                    if (error) { [request finish:nil error:@"Notification authorization failed."]; return; }
                    if (!granted) { [request finish:@NO error:nil]; return; }
                    request.submitted = YES;
                    @try {
                        UNMutableNotificationContent *content = [UNMutableNotificationContent new];
                        content.title = title;
                        content.body = body;
                        content.sound = UNNotificationSound.defaultSound;
                        UNNotificationRequest *alert = [UNNotificationRequest requestWithIdentifier:NSUUID.UUID.UUIDString
                            content:content trigger:nil];
                        [center addNotificationRequest:alert withCompletionHandler:^(NSError *failure) {
                            dispatch_async(dispatch_get_main_queue(), ^{
                                [target finish:failure ? nil : @YES error:failure ? @"Cannot schedule notification." : nil];
                            });
                        }];
                    } @catch (NSException *exception) {
                        [request finish:nil error:@"Cannot schedule notification."];
                    }
                });
            }];
    } @catch (NSException *exception) {
        [self finish:nil error:@"Cannot request notification authorization."];
    }
}
@end

static void cancelNotifications(BOOL terminating) {
    for (SurfaceLocalNotification *request in liveNotifications.allObjects) {
        if (terminating) [request finish:nil error:@"Notification host closed."];
        else if (!request.submitted) [request finish:@NO error:nil];
    }
}

static void showNotification(NSString *op, NSDictionary *args, NotificationReply done) {
    NSString *title = args[@"title"], *body = args[@"body"];
    if (![op isEqual:@"show"] || ![title isKindOfClass:NSString.class] || ![body isKindOfClass:NSString.class] ||
        ![title stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
        done(nil, @"Invalid notification or text."); return;
    }
    if (!NSBundle.mainBundle.bundleIdentifier.length) {
        done(nil, @"Notifications require an application bundle."); return;
    }
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        liveNotifications = [NSMutableSet set];
#if TARGET_OS_IOS
        NSNotificationCenter *events = NSNotificationCenter.defaultCenter;
        [events addObserverForName:UIApplicationDidEnterBackgroundNotification object:nil queue:nil
            usingBlock:^(NSNotification *note) { cancelNotifications(NO); }];
        [events addObserverForName:UIApplicationWillTerminateNotification object:nil queue:nil
            usingBlock:^(NSNotification *note) { cancelNotifications(YES); }];
#endif
    });
#if TARGET_OS_IOS
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Notifications require an active application."); return;
    }
#endif
    UNUserNotificationCenter *center = nil;
    @try {
        center = UNUserNotificationCenter.currentNotificationCenter;
#if !TARGET_OS_IOS
        // The center's delegate is weak. Leave existing host behavior intact.
        static SurfaceNotificationsDelegate *delegate;
        if (center && !center.delegate) {
            if (!delegate) delegate = [SurfaceNotificationsDelegate new];
            center.delegate = delegate;
        }
#endif
    } @catch (NSException *exception) {
        done(nil, @"Notification center unavailable."); return;
    }
    if (!center) { done(nil, @"Notification center unavailable."); return; }
    SurfaceLocalNotification *request = [SurfaceLocalNotification new];
    request.reply = done;
    [liveNotifications addObject:request];
    __weak SurfaceLocalNotification *target = request;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 120 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [target finish:nil error:@"Notification request timed out."];
    });
    [request post:center title:title body:body];
}
