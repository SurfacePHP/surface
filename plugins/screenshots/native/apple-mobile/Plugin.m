#import "SurfaceApplePlugin.h"

#if TARGET_OS_IOS
#import <dispatch/dispatch.h>
#include <math.h>

@interface SurfaceRecordingObserver : NSObject
@property(nonatomic, strong) UIScreen *screen;
@property(nonatomic, strong) NSMutableArray<NSNumber *> *changes;
@property(nonatomic) BOOL visible;
@end
static SurfaceRecordingObserver *observer;

static void stopObserving(void) {
    if (observer) [NSNotificationCenter.defaultCenter removeObserver:observer];
    observer = nil;
}

@implementation SurfaceRecordingObserver
- (void)refresh:(NSNotification *)notification {
    if (observer != self || self.visible == self.screen.isCaptured) return;
    self.visible = self.screen.isCaptured;
    if (self.changes.count == 32) [self.changes removeObjectAtIndex:0];
    [self.changes addObject:@(self.visible)];
}
- (instancetype)initWithScreen:(UIScreen *)screen {
    if ((self = [super init])) {
        _screen = screen;
        _visible = screen.isCaptured;
        _changes = [NSMutableArray new];
        [NSNotificationCenter.defaultCenter addObserver:self selector:@selector(refresh:)
            name:UIScreenCapturedDidChangeNotification object:screen];
        [NSNotificationCenter.defaultCenter addObserver:self selector:@selector(refresh:)
            name:UIApplicationDidBecomeActiveNotification object:nil];
    }
    return self;
}
@end

@interface SurfaceWindowCapture : NSObject
@property(nonatomic, copy) SurfaceCompletion reply;
@property(nonatomic, copy) NSString *path;
@property(atomic) BOOL cancelled;
@end
static SurfaceWindowCapture *activeCapture;

@implementation SurfaceWindowCapture
- (void)finish:(NSString *)error {
    if (error || self.cancelled) {
        self.cancelled = YES;
        [NSFileManager.defaultManager removeItemAtPath:self.path error:NULL];
    }
    if (activeCapture != self) return;
    activeCapture = nil;
    SurfaceCompletion complete = self.reply;
    self.reply = nil;
    complete(error ? nil : self.path, error);
}
+ (void)interrupt:(NSNotification *)notification {
    [activeCapture finish:@"Window capture interrupted"];
    if ([notification.name isEqual:UIApplicationWillTerminateNotification]) stopObserving();
}
+ (void)capture:(UIWindow *)window reply:(SurfaceCompletion)reply {
    if (activeCapture) { reply(nil, @"Window capture busy"); return; }
    CGRect bounds = window.bounds;
    CGFloat scale = window.screen.scale;
    double pixels = bounds.size.width * bounds.size.height * scale * scale;
    if (!window || CGRectIsEmpty(bounds) || !isfinite(pixels) || pixels <= 0 || pixels > 33554432) {
        reply(nil, @"No active application window or invalid dimensions"); return;
    }
    SurfaceWindowCapture *request = activeCapture = [self new];
    request.reply = reply;
    request.path = [NSTemporaryDirectory() stringByAppendingPathComponent:
        [NSUUID.UUID.UUIDString stringByAppendingPathExtension:@"png"]];
    __weak SurfaceWindowCapture *owner = request;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 30 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        if (owner && owner == activeCapture) [owner finish:@"Window capture timed out"];
    });
    __block BOOL drawn = NO;
    UIImage *image = nil;
    @try {
        UIGraphicsImageRendererFormat *format = [UIGraphicsImageRendererFormat defaultFormat];
        format.scale = scale;
        UIGraphicsImageRenderer *renderer = [[UIGraphicsImageRenderer alloc] initWithBounds:bounds format:format];
        image = [renderer imageWithActions:^(UIGraphicsImageRendererContext *context) {
            drawn = [window drawViewHierarchyInRect:bounds afterScreenUpdates:YES];
        }];
    } @catch (NSException *exception) { drawn = NO; }
    if (!drawn || !image) { [request finish:@"Window capture failed"]; return; }
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_USER_INITIATED, 0), ^{
        @autoreleasepool {
            BOOL saved = NO;
            @try {
                NSData *png = request.cancelled ? nil : UIImagePNGRepresentation(image);
                saved = png.length && !request.cancelled && [png writeToFile:request.path
                    options:NSDataWritingAtomic | NSDataWritingFileProtectionComplete error:NULL];
            } @catch (NSException *exception) { saved = NO; }
            // The window may have closed while the atomic write was in flight.
            if (request.cancelled) [NSFileManager.defaultManager removeItemAtPath:request.path error:NULL];
            dispatch_async(dispatch_get_main_queue(), ^{
                [request finish:saved ? nil : @"Cannot save capture"];
            });
        }
    });
}
@end
#endif

SURFACE_APPLE_PLUGIN(screenshots, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        for (NSString *name in @[UIApplicationDidEnterBackgroundNotification, UIApplicationWillTerminateNotification])
            [NSNotificationCenter.defaultCenter addObserver:SurfaceWindowCapture.class selector:@selector(interrupt:)
                name:name object:nil];
    });
    BOOL active = UIApplication.sharedApplication.applicationState == UIApplicationStateActive;
    if ([op isEqualToString:@"watchRecording"]) {
        UIScreen *screen = active ? surface_apple_presenter().view.window.screen : nil;
        if (!screen) { done(nil, @"No active screen"); return; }
        if (screen != observer.screen) {
            stopObserving();
            observer = [[SurfaceRecordingObserver alloc] initWithScreen:screen];
        }
        [observer refresh:nil];
        done(@(observer.visible), nil); return;
    }
    if ([op isEqualToString:@"nextRecordingChange"]) {
        if (!observer) { done(nil, @"Start monitoring with watchRecording first"); return; }
        NSNumber *event = observer.changes.firstObject;
        if (event) [observer.changes removeObjectAtIndex:0];
        done(event, nil); return;
    }
    if ([op isEqualToString:@"stopWatching"]) {
        stopObserving();
        done(@YES, nil); return;
    }
    if ([op isEqualToString:@"isProtected"]) { done(@NO, nil); return; }
    if ([op isEqualToString:@"protect"]) {
        done(nil, @"iOS cannot block still screenshots; use SystemWindow::privacyShield for recording"); return;
    }
    if (![op isEqualToString:@"capture"]) { done(nil, @"Unknown screenshot operation"); return; }
    [SurfaceWindowCapture capture:active ? surface_apple_presenter().view.window : nil reply:done];
#else
    done(nil, @"Window capture is unavailable on tvOS");
#endif
})
