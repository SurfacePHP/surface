#import "SurfaceApplePlugin.h"
#import <AVFoundation/AVFoundation.h>
#import <dispatch/dispatch.h>
#include <math.h>

static AVSpeechSynthesizer *speaker;

static BOOL stopSpeech(void) {
    if (!speaker) return YES;
    return [speaker stopSpeakingAtBoundary:AVSpeechBoundaryImmediate] || !speaker.isSpeaking;
}

static BOOL speechLanguage(NSString *language) {
    if (![language isKindOfClass:NSString.class] || language.length > 47) return NO;
    if (!language.length) return YES;
    BOOL first = YES;
    for (NSString *part in [language componentsSeparatedByString:@"-"]) {
        if (part.length < (first ? 2 : 1) || part.length > 8) return NO;
        for (NSUInteger i = 0; i < part.length; i++) {
            unichar c = [part characterAtIndex:i];
            if (!(c >= 'a' && c <= 'z') && !(c >= 'A' && c <= 'Z') &&
                    (first || c < '0' || c > '9')) return NO;
        }
        first = NO;
    }
    return YES;
}

@interface SurfaceSpeechLifecycle : NSObject
@end
@implementation SurfaceSpeechLifecycle
+ (void)stop:(NSNotification *)notification {
    @try { stopSpeech(); }
    @catch (NSException *exception) {}
    speaker = nil;
}
@end

SURFACE_APPLE_PLUGIN(text_to_speech, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if ([op isEqualToString:@"isSpeaking"]) { done(@(speaker.isSpeaking), nil); return; }
    if ([op isEqualToString:@"stop"]) {
        @try {
            if (stopSpeech()) done(@YES, nil);
            else done(nil, @"Cannot stop speech");
        } @catch (NSException *exception) { done(nil, @"Cannot stop speech"); }
        return;
    }
    NSString *text = args[@"text"], *language = args[@"language"];
    NSNumber *speed = args[@"rate"];
    if (![op isEqualToString:@"speak"] || ![text isKindOfClass:NSString.class] ||
        ![text stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length ||
        [text rangeOfString:@"\0"].location != NSNotFound || !speechLanguage(language) ||
        ![speed isKindOfClass:NSNumber.class] || CFGetTypeID((__bridge CFTypeRef)speed) == CFBooleanGetTypeID() ||
        !isfinite(speed.doubleValue) || speed.doubleValue < 0.1 || speed.doubleValue > 4) {
        done(nil, @"Invalid speech request"); return;
    }
#if TARGET_OS_IOS
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"Speech requires an active app"); return;
    }
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        for (NSString *name in @[UIApplicationDidEnterBackgroundNotification, UIApplicationWillTerminateNotification])
            [NSNotificationCenter.defaultCenter addObserver:SurfaceSpeechLifecycle.class selector:@selector(stop:)
                name:name object:nil];
    });
#endif
    @try {
        AVSpeechUtterance *phrase = [AVSpeechUtterance speechUtteranceWithString:text];
        if (!phrase) { done(nil, @"Speech unavailable"); return; }
        if (language.length) {
            phrase.voice = [AVSpeechSynthesisVoice voiceWithLanguage:language];
            if (!phrase.voice) { done(nil, @"Voice unavailable"); return; }
        }
        phrase.rate = MIN(AVSpeechUtteranceMaximumSpeechRate, MAX(AVSpeechUtteranceMinimumSpeechRate,
            AVSpeechUtteranceDefaultSpeechRate * speed.floatValue));
        if (!speaker) speaker = [AVSpeechSynthesizer new];
        if (!speaker) { done(nil, @"Speech engine unavailable"); return; }
        if (!stopSpeech()) { done(nil, @"Cannot stop previous speech"); return; }
        [speaker speakUtterance:phrase];
        done(@YES, nil);
    } @catch (NSException *exception) {
        done(nil, @"Speech unavailable");
    }
})
