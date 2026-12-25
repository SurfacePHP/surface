#import <UserNotifications/UserNotifications.h>
#define PLUGIN_ID "notifications"
#include "abi.h"
#include "requests.h"

@interface SurfaceNotificationsDelegate : NSObject <UNUserNotificationCenterDelegate>
@end

@implementation SurfaceNotificationsDelegate
- (void)userNotificationCenter:(UNUserNotificationCenter *)center
      willPresentNotification:(UNNotification *)notification
        withCompletionHandler:(void (^)(UNNotificationPresentationOptions))completionHandler {
    completionHandler(UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionSound);
}
@end

#include "../apple-notifications.h"

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) cancelNotifications(YES);
    else dispatch_async(dispatch_get_main_queue(), ^{ cancelNotifications(YES); });
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    return submit(operation, payload, ^(NSString *token) {
        showNotification(operation, payload, ^(id value, NSString *error) {
            finish_request(token, error ? failure(error) : success(value));
        });
    });
}
