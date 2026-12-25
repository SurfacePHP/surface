#import <Foundation/Foundation.h>
#import <math.h>
#import <stdio.h>

#if defined(__APPLE__) && !defined(SURFACE_TEST_MACOS)
#import <TargetConditionals.h>
#undef TARGET_OS_IOS
#define TARGET_OS_IOS 1
#undef TARGET_OS_OSX
#define TARGET_OS_OSX 0
#endif
static int calls, replies, checks, failures;
static void check(BOOL valid, const char *expression, const char *file, int line) {
    ++checks;
    if (!valid) {
        fprintf(stderr, "FAIL %s:%d %s\n", file, line, expression);
        ++failures;
    }
}
#define CHECK(...) check(!!(__VA_ARGS__), #__VA_ARGS__, __FILE__, __LINE__)

#ifdef GNUSTEP
typedef const void *CFTypeRef;
#define CFBooleanGetTypeID() 1
#define CFGetTypeID(value) ([(__bridge id)(value) isKindOfClass:[@YES class]] ? 1 : 2)
#endif

// The manual clock holds scheduled work until fire() or drain() is called.
typedef void (^Task)(void);
@interface Scheduled : NSObject
@property(nonatomic, copy) Task task;
@property(nonatomic) uint64_t delay;
@property(nonatomic, strong) NSObject *queue;
@end
@implementation Scheduled
@end
static NSMutableArray<Scheduled *> *tasks;
static NSObject *mainQueue;
static NSObject *currentQueue;

#import "SurfaceApplePlugin.h"

// Observe the plugin callback itself. The actual bridge intentionally ignores
// further completions; relying on that here would hide a late provider reply.
#undef SURFACE_APPLE_PLUGIN
#define SURFACE_APPLE_PLUGIN(name, ...) static const SurfaceOperation operation = __VA_ARGS__;

static void __attribute__((unused)) scheduleTask(uint64_t delay, NSObject *queue, Task work) {
    CHECK(queue && work);
    Scheduled *item = [Scheduled new];
    item.task = work;
    item.delay = delay;
    item.queue = queue;
    [tasks addObject:item];
}

static void runTask(Scheduled *item) {
    [tasks removeObjectIdenticalTo:item];
    NSObject *old = currentQueue;
    currentQueue = item.queue;
    item.task();
    currentQueue = old;
}
static void __attribute__((unused)) fire(unsigned seconds) {
    for (Scheduled *item in [tasks copy]) {
        if (item.delay == seconds * 1000000000ULL) {
            runTask(item);
            return;
        }
    }
    CHECK(!"Missing scheduled task");
}
static void __attribute__((unused)) flush(void) {
    for (unsigned i = 0; i < 1000; ++i) {
        Scheduled *next = nil;
        for (Scheduled *item in tasks) if (!item.delay) { next = item; break; }
        if (!next) return;
        runTask(next);
    }
    CHECK(!"Queue did not settle");
}
static void drain(void) {
    for (unsigned i = 0; tasks.count && i < 1000; ++i) {
        Scheduled *next = tasks.firstObject;
        for (Scheduled *item in tasks) if (item.delay < next.delay) next = item;
        runTask(next);
    }
    CHECK(tasks.count == 0);
}

#ifndef NSEC_PER_SEC
#define NSEC_PER_SEC 1000000000ULL
#endif
#undef dispatch_queue_t
#define dispatch_queue_t NSObject *
#undef dispatch_get_main_queue
#define dispatch_get_main_queue() mainQueue
#undef dispatch_get_global_queue
#define dispatch_get_global_queue(...) [NSObject new]
#undef dispatch_queue_create
#define dispatch_queue_create(...) [NSObject new]
#undef dispatch_time
#define dispatch_time(now, duration) (duration)
#undef dispatch_after
#define dispatch_after(delay, queue, ...) scheduleTask(delay, queue, __VA_ARGS__)
#undef dispatch_async
#define dispatch_async(queue, ...) scheduleTask(0, queue, __VA_ARGS__)
#ifndef NSEC_PER_MSEC
#define NSEC_PER_MSEC 1000000ULL
#endif

#if defined(SURFACE_TEST_MACOS) || defined(SURFACE_TEST_BRIDGE)
// NSH runs the PHP dispatcher on its own thread. The ABI must return
// without waiting for AppKit; tasks run later on the manual main queue.
@interface TestThread : NSObject
@end
@implementation TestThread
+ (BOOL)isMainThread { return currentQueue == mainQueue; }
@end
#define NSThread TestThread
static NSTimeInterval testUptime;
@interface TestProcessInfo : NSObject
@property(nonatomic, readonly) NSTimeInterval systemUptime;
@property(nonatomic, readonly) NSDictionary *environment;
@end
static NSDictionary *processEnv;
@implementation TestProcessInfo
+ (instancetype)processInfo { return [self new]; }
- (NSTimeInterval)systemUptime { return testUptime; }
- (NSDictionary *)environment { return processEnv ?: @{}; }
@end
#define NSProcessInfo TestProcessInfo
#endif

// Explicit usage descriptions, independent of the host's Info.plist.
static NSDictionary *purposes;
@interface TestBundle : NSObject
+ (instancetype)mainBundle;
- (id)objectForInfoDictionaryKey:(NSString *)key;
- (NSString *)bundleIdentifier;
@end
@implementation TestBundle
+ (instancetype)mainBundle { return [self new]; }
- (id)objectForInfoDictionaryKey:(NSString *)key { return purposes[key]; }
- (NSString *)bundleIdentifier { return @"dev.surfacephp.fixture"; }
@end
#define NSBundle TestBundle

static NSError * __attribute__((unused)) problem(NSInteger code) {
    return [NSError errorWithDomain:@"Fixture" code:code userInfo:@{NSLocalizedDescriptionKey: @"Test provider failure"}];
}

#if defined(SURFACE_TEST_BRIDGE) || defined(SURFACE_TEST_DEVICE)
#import <dispatch/dispatch.h>
#include PLUGIN_SOURCE
#else
@interface Reply : NSObject
@property(nonatomic) NSInteger count;
@property(nonatomic, strong) id value;
@property(nonatomic, copy) NSString *error;
@property(nonatomic, copy) NSString *token;
@end
@implementation Reply
@end

static Reply *call(NSString *name, NSDictionary *arguments);
#ifdef TEST_SETUP
#include TEST_SETUP
#endif
#ifdef SURFACE_TEST_SHARE
#define NSHomeDirectory() [NSFileManager.defaultManager.currentDirectoryPath stringByAppendingPathComponent:@"Home"]
#endif
#include PLUGIN_SOURCE

#ifdef SURFACE_TEST_MACOS
static NSDictionary *invokeABI(NSString *name, NSDictionary *arguments) {
    CHECK(surface_plugin_abi_version() == 1 && !strcmp(surface_plugin_id(), PLUGIN_ID));
    NSData *data = [NSJSONSerialization dataWithJSONObject:arguments options:0 error:NULL];
    NSString *json = [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding];
    NSObject *previous = currentQueue;
    currentQueue = [NSObject new];
    char *raw = surface_plugin_call(name.UTF8String, json.UTF8String);
    currentQueue = previous;
    CHECK(raw);
    if (!raw) return nil;
    NSDictionary *result = [NSJSONSerialization JSONObjectWithData:[NSData dataWithBytes:raw length:strlen(raw)]
        options:0 error:NULL];
    surface_plugin_free(raw);
    CHECK([result isKindOfClass:NSDictionary.class] && [result[@"ok"] isKindOfClass:NSNumber.class]);
    return result;
}
static void acceptResult(Reply *reply, NSDictionary *result) {
    if ([result[@"ok"] boolValue]) {
        id value = result[@"value"];
        CHECK(value != nil);
        reply.value = value == NSNull.null ? nil : value;
    } else {
        CHECK([result[@"error"] length]);
        reply.error = result[@"error"];
    }
    ++replies;
    ++reply.count;
    CHECK(reply.count == 1);
}
static void collect(Reply *reply) {
    if (!reply.token) return;
    NSDictionary *args = @{@"request": reply.token};
    NSDictionary *result = invokeABI(@"poll", args);
    CHECK(![result[@"ok"] boolValue] || [result[@"value"][@"done"] boolValue]);
    if ([result[@"ok"] boolValue] && ![result[@"value"][@"done"] boolValue]) return;
    acceptResult(reply, [result[@"ok"] boolValue] ? success(result[@"value"][@"value"]) : result);
    CHECK(![invokeABI(@"poll", args)[@"ok"] boolValue]);
    reply.token = nil;
}
static Reply *call(NSString *name, NSDictionary *arguments) {
    Reply *reply = [Reply new];
    ++calls;
    NSDictionary *result = invokeABI(name, arguments);
    id value = result[@"value"];
    if ([value isKindOfClass:NSDictionary.class] && value[@"request"]) {
        reply.token = value[@"request"];
        CHECK(reply.token.length);
        flush();
    } else acceptResult(reply, result);
    return reply;
}
#else
static void collect(Reply *reply) {}
static Reply *call(NSString *name, NSDictionary *arguments) {
    Reply *reply = [Reply new];
    ++calls;
    operation(name, arguments, ^(id value, NSString *error) {
        ++replies;
        ++reply.count;
        CHECK(reply.count == 1);
        CHECK(!error || error.length > 0);
        reply.value = value;
        reply.error = error;
    });
    return reply;
}
#endif

// NSNumber equality alone treats @0 as @NO and @1 as @YES. The JSON bridge
// preserves that distinction, including values inside dictionaries and arrays.
static BOOL sameJSON(id expected, id actual) {
    if (!expected) return !actual;
    if (![expected isEqual:actual]) return NO;
    if ([expected isKindOfClass:NSNumber.class]) {
        return (CFGetTypeID((__bridge CFTypeRef)expected) == CFBooleanGetTypeID()) ==
               (CFGetTypeID((__bridge CFTypeRef)actual) == CFBooleanGetTypeID());
    }
    if ([expected isKindOfClass:NSDictionary.class]) {
        for (NSString *key in expected) if (!sameJSON(expected[key], actual[key])) return NO;
    } else if ([expected isKindOfClass:NSArray.class]) {
        for (NSUInteger i = 0; i < [expected count]; ++i) if (!sameJSON(expected[i], actual[i])) return NO;
    }
    return YES;
}

static void expect(Reply *reply, id value) {
    collect(reply);
    if (reply.error) fprintf(stderr, "Unexpected error: %s\n", reply.error.UTF8String);
    CHECK(reply.count == 1 && !reply.error && sameJSON(value, reply.value));
}
static void reject(Reply *reply, NSString *message) {
    collect(reply);
    if (![reply.error containsString:message])
        fprintf(stderr, "Expected '%s' in %s\n", message.UTF8String, reply.error.UTF8String ?: "(no error)");
    CHECK(reply.count == 1 && reply.error && [reply.error containsString:message]);
}
#endif

#include TEST_SOURCE

int main(void) {
    @autoreleasepool {
        tasks = [NSMutableArray new];
        currentQueue = mainQueue = [NSObject new];
        test();
        drain();
        CHECK(calls == replies);
        printf("%s %d calls, %d assertions\n", failures ? "FAIL" : "PASS", calls, checks);
        return failures ? 1 : 0;
    }
}
