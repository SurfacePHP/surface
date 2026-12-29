#import "SurfaceApplePlugin.h"
#import <AVFoundation/AVFoundation.h>

static AVAudioRecorder *recorder;
static NSURL *file;
static BOOL paused, asking;
static NSString *oldCategory, *oldMode;
static AVAudioSessionCategoryOptions oldOptions;

static void cleanup(BOOL discard) {
    AVAudioRecorder *current = recorder;
    recorder = nil;
    paused = NO;
    current.delegate = nil;
    [current stop];
    if (discard && file) [NSFileManager.defaultManager removeItemAtURL:file error:NULL];
    file = nil;
    if (oldCategory) {
        AVAudioSession *session = AVAudioSession.sharedInstance;
        [session setActive:NO withOptions:AVAudioSessionSetActiveOptionNotifyOthersOnDeactivation error:NULL];
        [session setCategory:oldCategory mode:oldMode options:oldOptions error:NULL];
        oldCategory = nil;
    }
}

@interface SurfaceNoteRecorderDelegate : NSObject <AVAudioRecorderDelegate>
@end
@implementation SurfaceNoteRecorderDelegate
- (void)audioRecorderEncodeErrorDidOccur:(AVAudioRecorder *)source error:(NSError *)error {
    if (source == recorder) cleanup(YES);
}
- (void)audioRecorderDidFinishRecording:(AVAudioRecorder *)source successfully:(BOOL)success {
    if (source == recorder) cleanup(YES);
}
@end

SURFACE_APPLE_PLUGIN(audio_recorder, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    AVAudioSession *session = AVAudioSession.sharedInstance;
    BOOL granted = session.recordPermission == AVAudioSessionRecordPermissionGranted;
    if ([op isEqual:@"status"]) {
        done(@{@"state": !recorder ? @"idle" : paused ? @"paused" : @"recording", @"granted": @(granted)}, nil);
        return;
    }
    if ([op isEqual:@"permission"]) {
        if (asking) { done(nil, @"busy"); return; }
        asking = YES;
        [session requestRecordPermission:^(BOOL allowed) {
            dispatch_async(dispatch_get_main_queue(), ^{ asking = NO; done(@(allowed), nil); });
        }];
        return;
    }
    if ([op isEqual:@"cancel"]) {
        BOOL active = recorder != nil;
        cleanup(YES);
        done(@(active), nil);
        return;
    }
    if ([op isEqual:@"start"]) {
        if (recorder || asking) { done(nil, @"busy"); return; }
        if (!granted) { done(nil, @"denied"); return; }
        if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
            done(nil, @"inactive"); return;
        }
        const char *base = getenv("SURFACE_DATA_DIR");
        if (!base) { done(nil, @"unavailable"); return; }
        static SurfaceNoteRecorderDelegate *delegate;
        static dispatch_once_t once;
        dispatch_once(&once, ^{
            delegate = [SurfaceNoteRecorderDelegate new];
            NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
            [center addObserverForName:UIApplicationDidEnterBackgroundNotification object:nil
                queue:NSOperationQueue.mainQueue usingBlock:^(NSNotification *note) { cleanup(YES); }];
            [center addObserverForName:AVAudioSessionInterruptionNotification object:nil
                queue:NSOperationQueue.mainQueue usingBlock:^(NSNotification *note) {
                    if ([note.userInfo[AVAudioSessionInterruptionTypeKey] unsignedIntegerValue] == AVAudioSessionInterruptionTypeBegan)
                        cleanup(YES);
                }];
        });
        oldCategory = session.category;
        oldMode = session.mode;
        oldOptions = session.categoryOptions;
        if (![session setCategory:AVAudioSessionCategoryRecord error:NULL] || ![session setActive:YES error:NULL]) {
            cleanup(YES); done(nil, @"unavailable"); return;
        }
        NSString *name = [NSUUID.UUID.UUIDString stringByAppendingString:@".m4a"];
        file = [[NSURL fileURLWithPath:[NSString stringWithUTF8String:base]] URLByAppendingPathComponent:name];
        NSDictionary *settings = @{AVFormatIDKey: @(kAudioFormatMPEG4AAC), AVSampleRateKey: @44100,
            AVNumberOfChannelsKey: @1, AVEncoderBitRateKey: @96000};
        recorder = [[AVAudioRecorder alloc] initWithURL:file settings:settings error:NULL];
        recorder.delegate = delegate;
        if (![recorder record]) { cleanup(YES); done(nil, @"unavailable"); return; }
        done(@YES, nil);
        return;
    }
    if (!recorder) { done(nil, @"invalid-state"); return; }
    if ([op isEqual:@"pause"] && !paused) {
        [recorder pause]; paused = YES; done(@YES, nil);
    } else if ([op isEqual:@"resume"] && paused) {
        if (![recorder record]) { cleanup(YES); done(nil, @"unavailable"); return; }
        paused = NO; done(@YES, nil);
    } else if ([op isEqual:@"stop"]) {
        NSString *path = file.path;
        NSTimeInterval duration = recorder.currentTime;
        cleanup(NO);
        if (duration <= 0 || ![NSFileManager.defaultManager attributesOfItemAtPath:path error:NULL].fileSize) {
            [NSFileManager.defaultManager removeItemAtPath:path error:NULL];
            done(nil, @"unavailable"); return;
        }
        done(path, nil);
    } else {
        done(nil, @"invalid-state");
    }
})
