#import "SurfaceApplePlugin.h"
#import <dispatch/dispatch.h>
#include <math.h>
#include <stdlib.h>
#include <string.h>

// Check provider objects before passing them to Foundation. A provider may
// inadvertently pass a platform object, a non-finite number or a cyclic list.
static BOOL jsonValue(id value, unsigned depth)
{
    if (depth > 512) return NO;
    if (value == NSNull.null || [value isKindOfClass:NSString.class]) return YES;
    if ([value isKindOfClass:NSNumber.class]) return isfinite([value doubleValue]);
    if ([value isKindOfClass:NSArray.class]) {
        for (id item in value) if (!jsonValue(item, depth + 1)) return NO;
        return YES;
    }
    if (![value isKindOfClass:NSDictionary.class]) return NO;
    for (id key in value) {
        if (![key isKindOfClass:NSString.class] || !jsonValue(value[key], depth + 1)) return NO;
    }
    return YES;
}

static NSString *encoded(NSDictionary *envelope)
{
    @try {
        if (jsonValue(envelope, 0)) {
            NSData *data = [NSJSONSerialization dataWithJSONObject:envelope options:0 error:NULL];
            NSString *json = data ? [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding] : nil;
            if (json) return json;
        }
    } @catch (NSException *exception) {
        // Native objects and exception details must not escape the C ABI.
    }
    return @"{\"ok\":false,\"error\":\"Cannot encode native result\"}";
}

static char *encode(NSDictionary *envelope)
{
    return strdup(encoded(envelope).UTF8String);
}

static NSDictionary *success(id value)
{
    return @{@"ok": @YES, @"value": value ?: NSNull.null};
}

static NSDictionary *failure(NSString *error)
{
    return @{@"ok": @NO, @"error": [error isKindOfClass:NSString.class] && error.length
        ? error : @"Native operation failed"};
}

@interface SurfaceApplePending : NSObject
@property(nonatomic, copy) NSString *plugin, *result;
@property(nonatomic) NSTimeInterval deadline;
@end

@implementation SurfaceApplePending
@end

static NSMutableDictionary<NSString *, SurfaceApplePending *> *requests;

// Called under the requests monitor. A single bounded table avoids retaining
// a ten-minute timer for every completed call, even during a tight poll loop.
static SurfaceApplePending *lookup(NSString *token, NSTimeInterval now)
{
    SurfaceApplePending *entry = requests[token];
    if (entry && entry.deadline <= now) {
        [requests removeObjectForKey:token];
        return nil;
    }
    return entry;
}

char *surface_apple_request(const char *plugin, const char *operation, const char *payload,
                            SurfaceOperation handler)
{
    @autoreleasepool {
        static dispatch_once_t once;
        dispatch_once(&once, ^{ requests = [NSMutableDictionary new]; });
        NSString *name = operation ? [NSString stringWithUTF8String:operation] : nil;
        NSString *owner = plugin ? [NSString stringWithUTF8String:plugin] : nil;
        if (!name.length || !owner.length || !payload || !handler) return encode(failure(@"Invalid request"));
        id args = nil;
        @try {
            NSData *data = [[NSString stringWithUTF8String:payload] dataUsingEncoding:NSUTF8StringEncoding];
            if (data) args = [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL];
        } @catch (NSException *exception) {
            return encode(failure(@"Invalid request"));
        }
        if ([args isKindOfClass:NSArray.class] && [args count] == 0) args = @{};
        if (![args isKindOfClass:NSDictionary.class]) return encode(failure(@"Invalid request"));
        if ([name isEqualToString:@"poll"]) {
            NSString *token = args[@"request"];
            if (![token isKindOfClass:NSString.class] || token.length != 36)
                return encode(failure(@"Invalid request handle"));
            @synchronized (requests) {
                SurfaceApplePending *entry = lookup(token, NSProcessInfo.processInfo.systemUptime);
                if (![entry.plugin isEqual:owner]) return encode(failure(@"Unknown request"));
                if (!entry.result) return encode(success(@{@"done": @NO}));
                [requests removeObjectForKey:token];
                return strdup(entry.result.UTF8String);
            }
        }
        NSString *token = NSUUID.UUID.UUIDString;
        @synchronized (requests) {
            NSTimeInterval now = NSProcessInfo.processInfo.systemUptime;
            for (NSString *key in requests.allKeys) lookup(key, now);
            if (requests.count >= 256) return encode(failure(@"Too many outstanding requests"));
            SurfaceApplePending *entry = [SurfaceApplePending new];
            entry.plugin = owner;
            entry.deadline = now + 600;
            requests[token] = entry;
        }
        SurfaceCompletion complete = ^(id value, NSString *error) {
            @synchronized (requests) {
                SurfaceApplePending *entry = lookup(token, NSProcessInfo.processInfo.systemUptime);
                if (!entry || entry.result) return;
                // Snapshot mutable provider data before returning to the provider.
                entry.result = encoded(error ? failure(error) : success(@{@"done": @YES, @"value": value ?: NSNull.null}));
            }
        };
        dispatch_async(dispatch_get_main_queue(), ^{
            @synchronized (requests) {
                if (!lookup(token, NSProcessInfo.processInfo.systemUptime)) return;
            }
            @try {
                handler(name, args, complete);
            } @catch (NSException *exception) {
                complete(nil, @"Native operation failed");
            }
        });
        return encode(success(@{@"request": token}));
    }
}

#if TARGET_OS_IOS
UIViewController *surface_apple_presenter(void)
{
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) return nil;
    for (UIScene *scene in UIApplication.sharedApplication.connectedScenes) {
        if (![scene isKindOfClass:UIWindowScene.class] ||
            scene.activationState != UISceneActivationStateForegroundActive) continue;
        for (UIWindow *window in ((UIWindowScene *)scene).windows) {
            if (!window.isKeyWindow || window.hidden) continue;
            UIViewController *controller = window.rootViewController;
            // Avoid presenting over another system dialog.
            if (controller.presentedViewController) return nil;
            return controller;
        }
    }
    // Some hosts use the pre-scene app lifecycle.
    if (UIApplication.sharedApplication.connectedScenes.count == 0) {
        for (UIWindow *window in UIApplication.sharedApplication.windows) {
            if (!window.isKeyWindow || window.hidden) continue;
            UIViewController *controller = window.rootViewController;
            return controller.presentedViewController ? nil : controller;
        }
    }
    return nil;
}
#endif
