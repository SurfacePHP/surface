// Define a distinct SurfacePendingOperation class name in each plugin.
// The main queue owns the set and callbacks. A provider receives only a
// weak reference, so it cannot keep the PHP reply alive past the deadline.
#import <dispatch/dispatch.h>
#import <TargetConditionals.h>

#ifndef SurfacePendingOperation
#error Define SurfacePendingOperation before importing this helper
#endif

static inline BOOL surfaceBoolean(id value) {
    return [value isKindOfClass:NSNumber.class] &&
           CFGetTypeID((__bridge CFTypeRef)value) == CFBooleanGetTypeID();
}

static inline BOOL surfaceText(id value, NSUInteger bytes) {
    return [value isKindOfClass:NSString.class] && [value length] <= bytes &&
           [value lengthOfBytesUsingEncoding:NSUTF8StringEncoding] <= bytes &&
           [[value stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet] length] > 0;
}

static inline BOOL surfaceMatches(id value, NSString *pattern) {
    if (![value isKindOfClass:NSString.class] || ![value length]) return NO;
    NSRange range = [value rangeOfString:pattern options:NSRegularExpressionSearch];
    return range.location == 0 && range.length == [value length];
}

@interface SurfacePendingOperation : NSObject
@property(atomic) BOOL closed;
@property(nonatomic, copy) void (^onStop)(void);
+ (instancetype)begin:(SurfaceCompletion)reply seconds:(unsigned)seconds timeout:(NSString *)timeout;
+ (void)stopAll:(NSNotification *)note;
- (void)abort:(NSString *)error;
- (void)resolve:(id)value error:(NSString *)error;
- (SurfaceCompletion)callback;
@end

static NSMutableSet<SurfacePendingOperation *> *pendingOperations;

@implementation SurfacePendingOperation {
    SurfaceCompletion _reply;
    NSString *_timeout;
}

+ (instancetype)begin:(SurfaceCompletion)reply seconds:(unsigned)seconds timeout:(NSString *)timeout {
    if (!pendingOperations) {
        pendingOperations = [NSMutableSet new];
#if TARGET_OS_IOS
        [NSNotificationCenter.defaultCenter addObserver:self selector:@selector(stopAll:)
            name:UIApplicationWillTerminateNotification object:nil];
#endif
    }
    SurfacePendingOperation *task = [self new];
    task->_reply = [reply copy];
    task->_timeout = [timeout copy];
    [pendingOperations addObject:task];
    __weak SurfacePendingOperation *owner = task;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, seconds * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [owner stop:NO];
    });
    return task;
}

+ (void)stopAll:(NSNotification *)note {
    for (SurfacePendingOperation *task in pendingOperations.allObjects) [task stop:YES];
}

- (void)stop:(BOOL)shutdown {
    [self abort:shutdown ? @"host_closed" : _timeout];
}

- (void)abort:(NSString *)error {
    if (self.closed) return;
    void (^cleanup)(void) = self.onStop;
    [self resolve:nil error:error];
    // A cancel callback may synchronously call the provider's completion.
    @try { if (cleanup) cleanup(); }
    @catch (NSException *exception) {}
}

- (void)resolve:(id)value error:(NSString *)error {
    if (self.closed) return;
    self.closed = YES;
    SurfaceCompletion done = _reply;
    _reply = nil;
    self.onStop = nil;
    [pendingOperations removeObject:self];
    if (error && (![error isKindOfClass:NSString.class] || !error.length)) error = @"invalid_response";
    done(error ? nil : value, error);
}

- (SurfaceCompletion)callback {
    __weak SurfacePendingOperation *owner = self;
    return ^(id value, NSString *error) {
        dispatch_async(dispatch_get_main_queue(), ^{
            [owner resolve:value error:error];
        });
    };
}
@end
