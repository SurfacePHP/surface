#import <Foundation/Foundation.h>

typedef NSUInteger UNAuthorizationOptions;
typedef NSUInteger UNNotificationPresentationOptions;
typedef NSInteger UNAuthorizationStatus;
enum {
    UNAuthorizationOptionAlert = 4, UNAuthorizationOptionSound = 2,
    UNNotificationPresentationOptionBanner = 16, UNNotificationPresentationOptionSound = 2,
    UNAuthorizationStatusNotDetermined = 0, UNAuthorizationStatusDenied, UNAuthorizationStatusAuthorized,
    UNAuthorizationStatusProvisional, UNAuthorizationStatusEphemeral,
};
@interface UNNotificationSettings : NSObject
@property(nonatomic) UNAuthorizationStatus authorizationStatus;
@end
@implementation UNNotificationSettings
@end
@interface UNNotificationSound : NSObject
@end
@implementation UNNotificationSound
+ (instancetype)defaultSound { return [self new]; }
@end
@interface UNMutableNotificationContent : NSObject
@property(nonatomic, copy) NSString *title, *body;
@property(nonatomic, strong) UNNotificationSound *sound;
@end
@implementation UNMutableNotificationContent
@end
@interface UNNotificationRequest : NSObject
@property(nonatomic, copy) NSString *identifier;
@property(nonatomic, strong) UNMutableNotificationContent *content;
@end
@implementation UNNotificationRequest
+ (instancetype)requestWithIdentifier:(NSString *)key content:(UNMutableNotificationContent *)content trigger:(id)trigger {
    CHECK(key.length && content && !trigger);
    UNNotificationRequest *request = [self new];
    request.identifier = key;
    request.content = content;
    return request;
}
@end
@interface UNNotification : NSObject
@property(nonatomic, strong) UNNotificationRequest *request;
@end
@implementation UNNotification
@end
@class UNUserNotificationCenter;
@protocol UNUserNotificationCenterDelegate <NSObject>
@optional
- (void)userNotificationCenter:(UNUserNotificationCenter *)center
       willPresentNotification:(UNNotification *)notification
         withCompletionHandler:(void (^)(UNNotificationPresentationOptions))completionHandler;
@end
typedef void (^NotifyAccess)(BOOL, NSError *);
typedef void (^NotifySettings)(UNNotificationSettings *);
typedef void (^NotifyPosted)(NSError *);
@interface UNUserNotificationCenter : NSObject
@property(nonatomic, weak) id<UNUserNotificationCenterDelegate> delegate;
@property(nonatomic) BOOL failAccess, failAdd;
@property(nonatomic) unsigned prompts, reads, adds;
@property(nonatomic, copy) NotifyAccess authorization;
@property(nonatomic, copy) NotifySettings settings;
@property(nonatomic, copy) NotifyPosted posted;
@property(nonatomic, strong) UNNotificationRequest *last;
@end
static UNUserNotificationCenter *notifications;
@implementation UNUserNotificationCenter
+ (instancetype)currentNotificationCenter { CHECK(currentQueue == mainQueue); return notifications; }
- (void)requestAuthorizationWithOptions:(UNAuthorizationOptions)options completionHandler:(NotifyAccess)handler {
    CHECK(currentQueue == mainQueue && options == (UNAuthorizationOptionAlert | UNAuthorizationOptionSound));
    if (self.failAccess) [NSException raise:@"Authorization" format:@"Denied"];
    ++self.prompts;
    self.authorization = handler;
}
- (void)getNotificationSettingsWithCompletionHandler:(NotifySettings)handler {
    ++self.reads;
    self.settings = handler;
}
- (void)addNotificationRequest:(UNNotificationRequest *)request withCompletionHandler:(NotifyPosted)handler {
    CHECK(currentQueue == mainQueue);
    if (self.failAdd) [NSException raise:@"Submission" format:@"Failed"];
    ++self.adds;
    self.last = request;
    self.posted = handler;
}
@end
