#import <dispatch/dispatch.h>

// A private, copy-on-write defaults store. No process preferences are used.
static NSMutableDictionary *defaults;
@interface TestDefaults : NSObject
@end
@implementation TestDefaults
+ (instancetype)standardUserDefaults { return [self new]; }
- (id)objectForKey:(NSString *)key { return defaults[key]; }
- (NSArray *)arrayForKey:(NSString *)key {
    return [defaults[key] isKindOfClass:NSArray.class] ? defaults[key] : nil;
}
- (NSDictionary *)dictionaryForKey:(NSString *)key {
    return [defaults[key] isKindOfClass:NSDictionary.class] ? defaults[key] : nil;
}
- (void)setObject:(id)value forKey:(NSString *)key {
    CHECK(currentQueue == mainQueue && value && key.length);
    defaults[key] = [value copy];
}
- (void)removeObjectForKey:(NSString *)key {
    CHECK(currentQueue == mainQueue);
    [defaults removeObjectForKey:key];
}
@end
#define NSUserDefaults TestDefaults

@interface BGTask : NSObject
@property(nonatomic, copy) void (^expirationHandler)(void);
@property(nonatomic) unsigned completions;
@property(nonatomic) BOOL success;
@end
@implementation BGTask
- (void)setTaskCompletedWithSuccess:(BOOL)success {
    ++self.completions;
    CHECK(currentQueue == mainQueue && self.completions == 1);
    self.success = success;
}
@end
@interface BGAppRefreshTaskRequest : NSObject
@property(nonatomic, copy) NSString *identifier;
@property(nonatomic, copy) NSDate *earliestBeginDate;
@end
@implementation BGAppRefreshTaskRequest
- (instancetype)initWithIdentifier:(NSString *)key {
    if ((self = [super init])) self.identifier = key;
    return self;
}
@end
typedef void (^Launch)(BGTask *);
@interface BGTaskScheduler : NSObject
@property(nonatomic, copy) Launch launch;
@property(nonatomic) unsigned registrations, submissions, cancellations, failure;
@property(nonatomic, strong) BGAppRefreshTaskRequest *pending;
@property(nonatomic) BOOL deny;
@end
static BGTaskScheduler *scheduler;
static NSString *const expectedID = @"dev.surfacephp.fixture.refresh";
@implementation BGTaskScheduler
+ (instancetype)sharedScheduler { return scheduler; }
- (BOOL)registerForTaskWithIdentifier:(NSString *)key usingQueue:(dispatch_queue_t)queue launchHandler:(Launch)launch {
    ++self.registrations;
    CHECK(currentQueue == mainQueue && queue == mainQueue && [expectedID isEqual:key] && launch);
    if (self.deny) return NO;
    self.launch = launch;
    return YES;
}
- (BOOL)submitTaskRequest:(BGAppRefreshTaskRequest *)request error:(NSError **)error {
    ++self.submissions;
    CHECK(currentQueue == mainQueue && [request.identifier isEqual:expectedID] && request.earliestBeginDate);
    if (self.failure == 3) [NSException raise:@"Submission" format:@"Private job details"];
    if (self.failure == 2 && error) *error = problem(42);
    if (self.failure) return NO;
    self.pending = request;
    return YES;
}
- (void)cancelTaskRequestWithIdentifier:(NSString *)key {
    CHECK(currentQueue == mainQueue && [expectedID isEqual:key]);
    ++self.cancellations;
    self.pending = nil;
}
@end
