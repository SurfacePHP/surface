#import "SurfaceApplePlugin.h"
#include <string.h>
#include <math.h>
#define DECLARE(name) extern char *surface_plugin_##name##_call(const char *, const char *);
DECLARE(force_update)
DECLARE(background_tasks)
DECLARE(camera)
DECLARE(location)
DECLARE(screenshots)
DECLARE(shortcuts)
DECLARE(biometrics)
DECLARE(device)
DECLARE(network)
DECLARE(secure_storage)
typedef char *(*Call)(const char *, const char *);
static BOOL isBoolean(id value) {
    return [value isKindOfClass:NSNumber.class] && CFGetTypeID((__bridge CFTypeRef)value) == CFBooleanGetTypeID();
}
static NSDictionary *response(Call fn, const char *op, NSDictionary *args) {
    NSData *data = [NSJSONSerialization dataWithJSONObject:args options:0 error:NULL];
    NSString *json = [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding];
    char *raw = fn(op,json.UTF8String);
    NSCAssert(raw != NULL, @"Empty native reply");
    NSData *bytes = [NSData dataWithBytesNoCopy:raw length:strlen(raw) freeWhenDone:YES];
    NSDictionary *reply = [NSJSONSerialization JSONObjectWithData:bytes options:0 error:NULL];
    NSCAssert(isBoolean(reply[@"ok"]), @"Invalid native envelope");
    return reply;
}
static NSDictionary *invoke(Call fn, const char *op, NSDictionary *args) {
    NSDictionary *reply = response(fn, op, args);
    NSCAssert([reply[@"ok"] boolValue], @"%s: %@", op, reply);
    return reply[@"value"];
}
static id request(Call fn, const char *op, NSDictionary *args) {
    NSDictionary *pending = invoke(fn,op,args);
    for (int i=0; i<1400; ++i) {
        NSDictionary *result = invoke(fn,"poll",pending);
        NSCAssert(isBoolean(result[@"done"]), @"Invalid polling state");
        if ([result[@"done"] boolValue]) return result[@"value"];
        [NSThread sleepForTimeInterval:0.05];
    }
    [NSException raise:@"Timeout" format:@"%s",op];
    return nil;
}
#define CHECK(test) NSCAssert((test), @"Failed: %s", #test)
static void test(NSString *stage) {
    NSDictionary *device = invoke(surface_plugin_device_call, "info", @{});
    CHECK([device[@"platform"] isEqual:@"ios"] && [device[@"family"] isEqual:@"unix"]);
    NSDictionary *state = request(surface_plugin_network_call, "status", @{});
    CHECK(isBoolean(state[@"connected"]) && isBoolean(state[@"expensive"]) &&
          [state[@"transports"] isKindOfClass:NSArray.class]);
    CHECK(state[@"internet"] == NSNull.null && state[@"validated"] == NSNull.null);
    NSDictionary *pending = invoke(surface_plugin_force_update_call, "check", @{@"minimum":@17});
    CHECK([response(surface_plugin_network_call, "poll", pending)[@"error"] isEqual:@"Unknown request"]);
    NSDictionary *equal = nil;
    for (int i = 0; i < 100 && !equal; ++i) {
        NSDictionary *reply = invoke(surface_plugin_force_update_call, "poll", pending);
        if ([reply[@"done"] boolValue]) equal = reply[@"value"];
        else [NSThread sleepForTimeInterval:0.05];
    }
    CHECK(isBoolean(equal[@"required"]) && [equal[@"required"] isEqual:@NO]);
    CHECK([response(surface_plugin_force_update_call, "poll", pending)[@"error"] isEqual:@"Unknown request"]);
    NSDictionary *version = request(surface_plugin_force_update_call,"check",@{@"minimum":@18});
    CHECK([version[@"installed"] isEqual:@17] && isBoolean(version[@"required"]) && [version[@"required"] boolValue]);
    CHECK([request(surface_plugin_background_tasks_call,"drain",@{}) isEqual:@[]]);
    NSDictionary *item = @{@"id":@"abc",@"label":@"New"};
    CHECK([request(surface_plugin_shortcuts_call,"set",item) boolValue]);
    CHECK([request(surface_plugin_shortcuts_call,"ids",@{}) containsObject:@"abc"]);
    CHECK([request(surface_plugin_shortcuts_call,"remove",item) boolValue]);
    CHECK([request(surface_plugin_shortcuts_call,"ids",@{}) count]==0);
    CHECK([request(surface_plugin_shortcuts_call,"pin",item) isEqual:@NO]);
    CHECK(request(surface_plugin_shortcuts_call,"take",@{}) == NSNull.null);
    CHECK(isBoolean(request(surface_plugin_camera_call,"isAvailable",@{})));
    CHECK(isBoolean(request(surface_plugin_biometrics_call,"isAvailable",@{})));
    NSString *path = request(surface_plugin_screenshots_call,"capture",@{});
    UIImage *image = [UIImage imageWithContentsOfFile:path];
    CHECK(image.size.width > 0 && image.size.height > 0);
    CHECK([NSFileManager.defaultManager removeItemAtPath:path error:NULL]);
    id fix = request(surface_plugin_location_call,"current",@{});
    if ([stage isEqual:@"revoke"]) CHECK([fix isEqual:@NO]);
    else {
        CHECK([fix isKindOfClass:NSDictionary.class]);
        CHECK(fabs([fix[@"latitude"] doubleValue]-52.52)<0.01);
        CHECK(fabs([fix[@"longitude"] doubleValue]-13.405)<0.01);
        CHECK([fix[@"timestamp"] longLongValue] > 0 && [fix[@"accuracy"] doubleValue] >= 0);
    }
    NSDictionary *entry = @{@"key":@"fixture", @"value":@"Synthetic Ω"};
    id previous = request(surface_plugin_secure_storage_call, "get", entry);
    if ([stage isEqual:@"grant"]) {
        CHECK(previous == NSNull.null);
        CHECK([request(surface_plugin_secure_storage_call, "set", entry) isEqual:@YES]);
    } else if ([stage isEqual:@"revoke"]) {
        CHECK([previous isEqual:entry[@"value"]]);
        CHECK([request(surface_plugin_secure_storage_call, "delete", entry) isEqual:@YES]);
    } else {
        CHECK(previous == NSNull.null);
        CHECK([request(surface_plugin_secure_storage_call, "delete", entry) isEqual:@YES]);
    }
}
@interface Probe : UIResponder <UIApplicationDelegate>
@property(nonatomic,strong) UIWindow *window;
@end
@implementation Probe
- (BOOL)application:(UIApplication *)app didFinishLaunchingWithOptions:(NSDictionary *)options {
    self.window = [[UIWindow alloc] initWithFrame:UIScreen.mainScreen.bounds];
    self.window.rootViewController = [UIViewController new];
    self.window.rootViewController.view.backgroundColor = UIColor.systemBlueColor;
    [self.window makeKeyAndVisible];
    return YES;
}
- (void)applicationDidBecomeActive:(UIApplication *)app {
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW,NSEC_PER_SEC),dispatch_get_global_queue(QOS_CLASS_DEFAULT,0),^{
            NSString *result = @"PASS\n";
            NSString *stage = NSProcessInfo.processInfo.arguments.lastObject;
            if (![@[@"grant", @"revoke", @"grant-again"] containsObject:stage]) return;
            @try { test(stage); } @catch(NSException *e) { result = e.description; }
            NSString *documents = [NSHomeDirectory() stringByAppendingPathComponent:@"Documents"];
            [result writeToFile:[documents stringByAppendingPathComponent:stage]
                    atomically:YES encoding:NSUTF8StringEncoding error:NULL];
        });
    });
}
@end
int main(int argc,char **argv) {
    @autoreleasepool { return UIApplicationMain(argc,argv,nil,NSStringFromClass(Probe.class)); }
}
