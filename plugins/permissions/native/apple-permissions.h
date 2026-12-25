#import <TargetConditionals.h>
#import <AVFoundation/AVFoundation.h>
#import <dispatch/dispatch.h>
#if TARGET_OS_IOS
#import <Contacts/Contacts.h>
#import <UserNotifications/UserNotifications.h>
#else
#import <CoreLocation/CoreLocation.h>
#endif

typedef void (^PermissionReply)(id, NSString *);
@interface SurfacePermission : NSObject
#if !TARGET_OS_IOS
    <CLLocationManagerDelegate>
@property(nonatomic, strong) CLLocationManager *location;
#else
@property(nonatomic, strong) CNContactStore *contacts;
#endif
@property(nonatomic, copy) PermissionReply reply;
@property(nonatomic, copy) NSString *name;
@end

// Confine prompt ownership and completion to the main queue. A status read
// never starts a prompt and may run while the system is showing one.
static SurfacePermission *activePrompt;
static NSMutableSet<SurfacePermission *> *livePermissions;

@implementation SurfacePermission
- (void)finish:(BOOL)granted error:(NSString *)error {
    PermissionReply done = self.reply;
    if (!done) return;
    self.reply = nil;
#if !TARGET_OS_IOS
    self.location.delegate = nil;
    self.location = nil;
#else
    self.contacts = nil;
#endif
    NSDictionary *value = @{@"permission":self.name, @"granted":@(granted), @"shouldShowRationale":@NO};
    if (activePrompt == self) activePrompt = nil;
    [livePermissions removeObject:self];
    done(error ? nil : value, error);
}
#if !TARGET_OS_IOS
- (void)locationManagerDidChangeAuthorization:(CLLocationManager *)manager {
    if (self != activePrompt || self.location != manager) return;
    CLAuthorizationStatus status = manager.authorizationStatus;
    if (status != kCLAuthorizationStatusNotDetermined)
        [self finish:status == kCLAuthorizationStatusAuthorizedAlways error:nil];
}
#endif
@end

static void cancelPermissions(void) {
    for (SurfacePermission *item in livePermissions.allObjects)
        [item finish:NO error:@"Permission request interrupted."];
}

static void startPermission(SurfacePermission *item, NSString *name, BOOL ask) {
    __weak SurfacePermission *target = item;
    if (ask) {
        if (activePrompt) { [item finish:NO error:@"Permission request in progress."]; return; }
        activePrompt = item;
#if TARGET_OS_IOS
        if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
            [item finish:NO error:@"Permission prompt requires an active application."]; return;
        }
#endif
    }
    NSString *key = nil;
    AVMediaType media = nil;
    if ([name isEqual:@"camera"] || [name isEqual:@"microphone"]) {
        BOOL video = [name isEqual:@"camera"];
        media = video ? AVMediaTypeVideo : AVMediaTypeAudio;
        AVAuthorizationStatus status = [AVCaptureDevice authorizationStatusForMediaType:media];
        if (!ask || status != AVAuthorizationStatusNotDetermined) {
            [item finish:status == AVAuthorizationStatusAuthorized error:nil]; return;
        }
        key = video ? @"NSCameraUsageDescription" : @"NSMicrophoneUsageDescription";
    }
#if TARGET_OS_IOS
    else if ([name isEqual:@"contacts"]) {
        CNAuthorizationStatus status = [CNContactStore authorizationStatusForEntityType:CNEntityTypeContacts];
        if (!ask || status != CNAuthorizationStatusNotDetermined) {
            [item finish:status == CNAuthorizationStatusAuthorized error:nil]; return;
        }
        key = @"NSContactsUsageDescription";
    } else if ([name isEqual:@"notifications"]) {
        UNUserNotificationCenter *center = UNUserNotificationCenter.currentNotificationCenter;
        if (!center) { [item finish:NO error:@"Notification center unavailable."]; return; }
        if (ask) {
            [center requestAuthorizationWithOptions:UNAuthorizationOptionAlert | UNAuthorizationOptionSound
                completionHandler:^(BOOL allowed, NSError *error) {
                    dispatch_async(dispatch_get_main_queue(), ^{
                        [target finish:allowed error:error ? @"Notification authorization failed." : nil];
                    });
                }];
        } else {
            [center getNotificationSettingsWithCompletionHandler:^(UNNotificationSettings *settings) {
                dispatch_async(dispatch_get_main_queue(), ^{
                    UNAuthorizationStatus status = settings.authorizationStatus;
                    BOOL allowed = status == UNAuthorizationStatusAuthorized || status == UNAuthorizationStatusProvisional ||
                        status == UNAuthorizationStatusEphemeral;
                    [target finish:allowed error:settings ? nil : @"Notification settings unavailable."];
                });
            }];
        }
        return;
    }
#else
    else if ([name isEqual:@"location"]) {
        item.location = [CLLocationManager new];
        if (!item.location) { [item finish:NO error:@"Location service unavailable."]; return; }
        CLAuthorizationStatus status = item.location.authorizationStatus;
        if (!ask || status != kCLAuthorizationStatusNotDetermined) {
            [item finish:status == kCLAuthorizationStatusAuthorizedAlways error:nil]; return;
        }
        key = @"NSLocationUsageDescription";
    }
#endif
    if (!key) { [item finish:NO error:@"Unsupported permission."]; return; }
    NSString *purpose = [NSBundle.mainBundle objectForInfoDictionaryKey:key];
    if (![purpose isKindOfClass:NSString.class] ||
        ![purpose stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
        [item finish:NO error:[key stringByAppendingString:@" is required."]]; return;
    }
    if (media) {
        [AVCaptureDevice requestAccessForMediaType:media completionHandler:^(BOOL ok) {
            dispatch_async(dispatch_get_main_queue(), ^{ [target finish:ok error:nil]; });
        }];
        return;
    }
#if TARGET_OS_IOS
    item.contacts = [CNContactStore new];
    if (!item.contacts) { [item finish:NO error:@"Access to contacts unavailable."]; return; }
    [item.contacts requestAccessForEntityType:CNEntityTypeContacts completionHandler:^(BOOL ok, NSError *error) {
        dispatch_async(dispatch_get_main_queue(), ^{
            [target finish:ok error:error ? @"Cannot request access to contacts." : nil];
        });
    }];
#else
    item.location.delegate = item;
    [item.location requestWhenInUseAuthorization];
#endif
}

static void surfacePermission(NSString *op, NSDictionary *args, PermissionReply done) {
    NSString *name = args[@"permission"];
    BOOL ask = [op isEqual:@"request"];
    if (![name isKindOfClass:NSString.class] || (!ask && ![op isEqual:@"status"])) {
        done(nil, @"Invalid permission request."); return;
    }
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        livePermissions = [NSMutableSet set];
#if TARGET_OS_IOS
        NSNotificationCenter *events = NSNotificationCenter.defaultCenter;
        [events addObserverForName:UIApplicationDidEnterBackgroundNotification object:nil queue:nil
            usingBlock:^(NSNotification *note) { cancelPermissions(); }];
        [events addObserverForName:UIApplicationWillTerminateNotification object:nil queue:nil
            usingBlock:^(NSNotification *note) { cancelPermissions(); }];
#endif
    });
    SurfacePermission *item = [SurfacePermission new];
    item.name = name;
    item.reply = done;
    [livePermissions addObject:item];
#if !TARGET_OS_IOS
    name = @{@"android.permission.CAMERA":@"camera", @"android.permission.RECORD_AUDIO":@"microphone",
             @"android.permission.ACCESS_FINE_LOCATION":@"location",
             @"android.permission.ACCESS_COARSE_LOCATION":@"location"}[name] ?: name;
#endif
    @try { startPermission(item, name, ask); }
    @catch (NSException *exception) { [item finish:NO error:@"Permission service unavailable."]; }
    if (!item.reply) return;
    __weak SurfacePermission *target = item;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 120 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [target finish:NO error:@"Permission request timed out."];
    });
}
