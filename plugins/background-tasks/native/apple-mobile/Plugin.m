#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <BackgroundTasks/BackgroundTasks.h>
#import <UserNotifications/UserNotifications.h>
#import <dispatch/dispatch.h>
#include <math.h>

static NSString *identifier;
static NSString *const jobsKey = @"SurfacePendingJobs";
static NSString *const resultsKey = @"SurfaceCompletedJobs";

static BOOL whole(NSNumber *number, double minimum, double maximum) {
    if (![number isKindOfClass:NSNumber.class] || CFGetTypeID((__bridge CFTypeRef)number) == CFBooleanGetTypeID())
        return NO;
    double value = number.doubleValue;
    return value >= minimum && value <= maximum && trunc(value) == value;
}

// Keep the original keys. Never replace a malformed persisted queue with an
// apparently empty queue or expose corrupt values as completed integer IDs.
static NSMutableDictionary *pendingJobs(NSUserDefaults *store) {
    NSDictionary *jobs = [store objectForKey:jobsKey] ?: @{};
    if (![jobs isKindOfClass:NSDictionary.class]) return nil;
    for (NSString *key in jobs) {
        NSDictionary *job = jobs[key];
        if (![key isKindOfClass:NSString.class] || key.integerValue < 1 || key.integerValue > INT32_MAX ||
            ![key isEqual:@(key.integerValue).stringValue] || ![job isKindOfClass:NSDictionary.class] ||
            ![job[@"date"] isKindOfClass:NSDate.class] || !isfinite([job[@"date"] timeIntervalSinceNow]) ||
            ![job[@"title"] isKindOfClass:NSString.class] || ![job[@"body"] isKindOfClass:NSString.class]) return nil;
    }
    return [jobs mutableCopy];
}

static NSArray *completedJobs(NSUserDefaults *store) {
    NSArray *results = [store objectForKey:resultsKey] ?: @[];
    if (![results isKindOfClass:NSArray.class]) return nil;
    for (NSNumber *job in results) if (!whole(job, 1, INT32_MAX)) return nil;
    return results;
}

// One app refresh services every due ID. The OS chooses the actual launch time.
static BOOL schedule(NSDictionary *jobs) {
    if (!identifier || !jobs) return NO;
    @try {
        BGTaskScheduler *scheduler = BGTaskScheduler.sharedScheduler;
        if (!scheduler) return NO;
        if (!jobs.count) {
            [scheduler cancelTaskRequestWithIdentifier:identifier];
            return YES;
        }
        NSDate *first = nil;
        for (NSDictionary *job in jobs.allValues) first = first ? [first earlierDate:job[@"date"]] : job[@"date"];
        BGAppRefreshTaskRequest *request = [[BGAppRefreshTaskRequest alloc] initWithIdentifier:identifier];
        request.earliestBeginDate = first;
        return request && [scheduler submitTaskRequest:request error:NULL];
    } @catch (NSException *exception) {
        return NO;
    }
}

static void notify(NSString *key, NSDictionary *job) {
    if (![job[@"title"] length]) return;
    @try {
        UNMutableNotificationContent *content = [UNMutableNotificationContent new];
        content.title = job[@"title"];
        content.body = job[@"body"];
        UNNotificationRequest *request = [UNNotificationRequest requestWithIdentifier:
            [identifier stringByAppendingString:key] content:content trigger:nil];
        [UNUserNotificationCenter.currentNotificationCenter addNotificationRequest:request withCompletionHandler:nil];
    } @catch (NSException *exception) {
        // Alerts are optional and have no bearing on delivery of the ID.
    }
}

@interface SurfaceBackgroundRefresh : NSObject
@property(atomic) BOOL expired;
@end
@implementation SurfaceBackgroundRefresh
+ (void)resume:(NSNotification *)notification {
    // Recover pending IDs after restart or a failed follow-up submission.
    NSDictionary *jobs = pendingJobs(NSUserDefaults.standardUserDefaults);
    if (jobs.count) schedule(jobs);
}
- (BOOL)process {
    NSUserDefaults *store = NSUserDefaults.standardUserDefaults;
    NSMutableDictionary *jobs = pendingJobs(store);
    NSArray *completed = completedJobs(store);
    if (!jobs || !completed) return NO;
    NSMutableOrderedSet *results = [NSMutableOrderedSet orderedSetWithArray:completed];
    NSMutableDictionary *due = [NSMutableDictionary new];
    for (NSString *key in jobs.allKeys) {
        if (self.expired) break;
        if ([jobs[key][@"date"] timeIntervalSinceNow] > 0) continue;
        [results addObject:@(key.integerValue)];
        due[key] = jobs[key];
        [jobs removeObjectForKey:key];
    }
    if (self.expired) {
        schedule(pendingJobs(store));
        return NO;
    }
    if (due.count) {
        [store setObject:results.array forKey:resultsKey];
        [store setObject:jobs forKey:jobsKey];
        for (NSString *key in due) {
            if (self.expired) break;
            notify(key, due[key]);
        }
    }
    return schedule(jobs) && !self.expired;
}
+ (void)launch:(BGTask *)task {
    SurfaceBackgroundRefresh *refresh = [self new];
    // The expiration handler may be called on a different queue. Only the
    // main queue touches the store and signals completion, exactly once.
    task.expirationHandler = ^{ refresh.expired = YES; };
    dispatch_async(dispatch_get_main_queue(), ^{
        BOOL success = NO;
        @try { success = [refresh process]; }
        @catch (NSException *exception) { success = NO; }
        task.expirationHandler = nil;
        [task setTaskCompletedWithSuccess:success && !refresh.expired];
    });
}
@end
#endif

void surface_background_start(void) {
#if TARGET_OS_IOS
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        NSString *key = [NSBundle.mainBundle.bundleIdentifier stringByAppendingString:@".refresh"];
        @try {
            if (key && [BGTaskScheduler.sharedScheduler registerForTaskWithIdentifier:key
                usingQueue:dispatch_get_main_queue() launchHandler:^(BGTask *task) {
                    [SurfaceBackgroundRefresh launch:task];
                }]) {
                identifier = key;
                [NSNotificationCenter.defaultCenter addObserver:SurfaceBackgroundRefresh.class selector:@selector(resume:)
                    name:UIApplicationDidBecomeActiveNotification object:nil];
            }
        } @catch (NSException *exception) { identifier = nil; }
    });
#endif
}

SURFACE_APPLE_PLUGIN(background_tasks, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    NSUserDefaults *store = NSUserDefaults.standardUserDefaults;
    if ([op isEqualToString:@"drain"]) {
        NSArray *results = completedJobs(store);
        if (!results) { done(nil, @"Completed job queue is corrupt"); return; }
        [store removeObjectForKey:resultsKey];
        done(results, nil); return;
    }
    NSNumber *job = args[@"id"];
    if (!whole(job, 1, INT32_MAX)) { done(nil, @"Invalid job ID"); return; }
    if (!identifier) { done(nil, @"Background scheduler unavailable"); return; }
    NSMutableDictionary *jobs = pendingJobs(store);
    if (!jobs) { done(nil, @"Pending job queue is corrupt"); return; }
    NSString *key = @(job.integerValue).stringValue;
    if ([op isEqualToString:@"cancel"]) {
        [jobs removeObjectForKey:key];
    } else if ([op isEqualToString:@"schedule"] && whole(args[@"delaySeconds"], 0, NSDate.distantFuture.timeIntervalSinceNow)
               && [args[@"title"] isKindOfClass:NSString.class] &&
               [args[@"body"] isKindOfClass:NSString.class]) {
        jobs[key] = @{@"date":[NSDate dateWithTimeIntervalSinceNow:[args[@"delaySeconds"] doubleValue]],
                      @"title":args[@"title"], @"body":args[@"body"]};
    } else { done(nil, @"Invalid job"); return; }
    if (!schedule(jobs)) { done(nil, @"Cannot schedule background refresh"); return; }
    [store setObject:jobs forKey:jobsKey];
    done(@YES, nil);
#else
    done(nil, @"Background tasks unavailable on tvOS");
#endif
})
