#import <Foundation/Foundation.h>
enum { UIImpactFeedbackStyleMedium = 1 };
static BOOL hapticSupport, feedbackMissing;
static unsigned feedbackCount, engines, engineStops, plays;
static NSString *hapticFailure;
@interface UIImpactFeedbackGenerator : NSObject
@end
@implementation UIImpactFeedbackGenerator
- (instancetype)initWithStyle:(NSInteger)style {
    CHECK(currentQueue == mainQueue && style == UIImpactFeedbackStyleMedium);
    return feedbackMissing ? nil : [super init];
}
- (void)impactOccurred { ++feedbackCount; }
@end
#define CHHapticEventParameterIDHapticIntensity @"Intensity"
#define CHHapticEventTypeHapticContinuous @"Continuous"
@interface CHHapticEventParameter : NSObject
@property(nonatomic) float value;
@end
@implementation CHHapticEventParameter
- (instancetype)initWithParameterID:(NSString *)key value:(float)value {
    CHECK([key isEqual:CHHapticEventParameterIDHapticIntensity] && value > 0 && value <= 1);
    if ((self = [super init])) self.value = value;
    return self;
}
@end
@interface CHHapticEvent : NSObject
@property(nonatomic) double start, duration;
@property(nonatomic) float intensity;
@end
@implementation CHHapticEvent
- (instancetype)initWithEventType:(NSString *)type parameters:(NSArray *)params
                    relativeTime:(double)start duration:(double)duration {
    CHECK([type isEqual:CHHapticEventTypeHapticContinuous] && params.count == 1 && duration > 0 && duration <= 1);
    if ((self = [super init])) {
        self.start = start;
        self.duration = duration;
        self.intensity = ((CHHapticEventParameter *)params[0]).value;
    }
    return self;
}
@end
static NSArray<CHHapticEvent *> *played;
@interface CHHapticPattern : NSObject
@property(nonatomic, copy) NSArray *events;
@end
@implementation CHHapticPattern
- (instancetype)initWithEvents:(NSArray *)items parameters:(NSArray *)params error:(NSError **)error {
    CHECK(items.count && !params.count);
    if ([hapticFailure isEqual:@"pattern"]) return nil;
    if ((self = [super init])) self.events = items;
    return self;
}
@end
@protocol CHHapticPatternPlayer <NSObject>
- (BOOL)startAtTime:(double)time error:(NSError **)error;
@end
@interface Player : NSObject <CHHapticPatternPlayer>
@property(nonatomic, strong) CHHapticPattern *pattern;
@end
@implementation Player
- (BOOL)startAtTime:(double)time error:(NSError **)error {
    CHECK(time == 0);
    if ([hapticFailure isEqual:@"play"]) return NO;
    if ([hapticFailure isEqual:@"throw"]) [NSException raise:@"Play" format:@"No hardware"];
    ++plays;
    played = self.pattern.events;
    return YES;
}
@end
@interface CHHapticEngine : NSObject
@property(nonatomic) BOOL stopped;
@end
@implementation CHHapticEngine
+ (instancetype)capabilitiesForHardware { return [self new]; }
- (BOOL)supportsHaptics { return hapticSupport; }
- (instancetype)initAndReturnError:(NSError **)error {
    if ([hapticFailure isEqual:@"init"]) return nil;
    ++engines;
    return [super init];
}
- (BOOL)startAndReturnError:(NSError **)error { return ![hapticFailure isEqual:@"start"]; }
- (id<CHHapticPatternPlayer>)createPlayerWithPattern:(CHHapticPattern *)pattern error:(NSError **)error {
    if ([hapticFailure isEqual:@"player"]) return nil;
    Player *player = [Player new];
    player.pattern = pattern;
    return player;
}
- (void)stopWithCompletionHandler:(void (^)(NSError *))reply {
    CHECK(!self.stopped);
    self.stopped = YES;
    ++engineStops;
    if (reply) reply(nil);
}
@end
