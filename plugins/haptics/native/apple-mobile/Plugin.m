#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <CoreHaptics/CoreHaptics.h>
#import <dispatch/dispatch.h>
static BOOL boundedInteger(NSNumber *n, NSInteger maximum) {
    return [n isKindOfClass:NSNumber.class] && CFGetTypeID((__bridge CFTypeRef)n) != CFBooleanGetTypeID() &&
        n.integerValue >= 1 && n.integerValue <= maximum && n.doubleValue == n.integerValue;
}

static CHHapticEngine *activeEngine;
static id<CHHapticPatternPlayer> activePlayer;

static void stopEngine(CHHapticEngine *engine) {
    if (!engine) return;
    if (activeEngine == engine) {
        activePlayer = nil;
        activeEngine = nil;
    }
    @try { [engine stopWithCompletionHandler:nil]; }
    @catch (NSException *exception) { /* Hardware already disconnected. */ }
}

static void playEvents(NSArray *events, NSInteger elapsed, SurfaceCompletion done) {
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
        for (NSString *event in @[UIApplicationDidEnterBackgroundNotification, UIApplicationWillTerminateNotification]) {
            [center addObserverForName:event object:nil queue:nil
                usingBlock:^(NSNotification *note) { stopEngine(activeEngine); }];
        }
    });
    CHHapticEngine *engine = nil;
    id<CHHapticPatternPlayer> player = nil;
    BOOL started = NO;
    @try {
        NSError *error = nil;
        engine = [[CHHapticEngine alloc] initAndReturnError:&error];
        if (engine && [engine startAndReturnError:&error]) {
            CHHapticPattern *pattern = [[CHHapticPattern alloc] initWithEvents:events parameters:@[] error:&error];
            player = pattern ? [engine createPlayerWithPattern:pattern error:&error] : nil;
            started = player && [player startAtTime:0 error:&error];
        }
    } @catch (NSException *exception) {
        started = NO;
    }
    if (!started) {
        stopEngine(engine);
        done(nil, @"Cannot play haptic");
        return;
    }
    stopEngine(activeEngine);
    activeEngine = engine;
    activePlayer = player;
    __weak CHHapticEngine *owner = engine;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, (elapsed + 100) * NSEC_PER_MSEC), dispatch_get_main_queue(), ^{
        if (owner && activeEngine == owner) stopEngine(activeEngine);
    });
    done(@YES, nil);
}
#endif

SURFACE_APPLE_PLUGIN(haptics, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Haptics require an active application"); return;
    }
    if ([op isEqualToString:@"feedback"]) {
        if (![CHHapticEngine capabilitiesForHardware].supportsHaptics) { done(@NO, nil); return; }
        UIImpactFeedbackGenerator *generator = nil;
        @try {
            generator = [[UIImpactFeedbackGenerator alloc] initWithStyle:UIImpactFeedbackStyleMedium];
            [generator impactOccurred];
        } @catch (NSException *exception) { done(nil, @"Haptic feedback unavailable"); return; }
        done(generator ? @YES : @NO, nil);
        return;
    }
    NSArray *timings = nil;
    if ([op isEqualToString:@"pattern"]) timings = args[@"timings"];
    else if ([op isEqualToString:@"vibrate"] && args[@"milliseconds"]) timings = @[args[@"milliseconds"]];
    NSNumber *amplitude = args[@"amplitude"] ?: @255;
    if (![timings isKindOfClass:NSArray.class] || timings.count > 31 || timings.count % 2 != 1 ||
        !boundedInteger(amplitude, 255)) {
        done(nil, @"Invalid vibration pattern or amplitude"); return;
    }
    CHHapticEventParameter *intensity = [[CHHapticEventParameter alloc]
        initWithParameterID:CHHapticEventParameterIDHapticIntensity value:amplitude.floatValue / 255.0f];
    NSMutableArray *events = [NSMutableArray array];
    NSInteger elapsed = 0;
    for (NSUInteger i = 0; i < timings.count; i++) {
        NSNumber *duration = timings[i];
        if (!boundedInteger(duration, 1000) || elapsed + duration.integerValue > 5000) {
            done(nil, @"Invalid vibration duration"); return;
        }
        if (i % 2 == 0) [events addObject:[[CHHapticEvent alloc] initWithEventType:CHHapticEventTypeHapticContinuous
            parameters:@[intensity] relativeTime:elapsed / 1000.0 duration:duration.doubleValue / 1000.0]];
        elapsed += duration.integerValue;
    }
    if (![CHHapticEngine capabilitiesForHardware].supportsHaptics) { done(@NO, nil); return; }
    playEvents(events, elapsed, done);
#else
    done(@NO, nil);
#endif
})
