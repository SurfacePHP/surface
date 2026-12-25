#import "SurfaceApplePlugin.h"

#if TARGET_OS_IOS
#include "../apple-stream.h"

@interface SurfaceDocumentPicker : NSObject <UIDocumentPickerDelegate>
@property(nonatomic, strong) UIDocumentPickerViewController *picker;
@property(nonatomic, copy) SurfaceCompletion completion;
@property(nonatomic) NSUInteger limit;
@property(nonatomic) BOOL multiple, streaming;
@end
static SurfaceDocumentPicker *activePicker;

@implementation SurfaceDocumentPicker
- (SurfaceCompletion)take:(UIDocumentPickerViewController *)controller {
    if (activePicker != self || self.picker != controller) return nil;
    SurfaceCompletion done = self.completion;
    self.completion = nil;
    controller.delegate = nil;
    self.picker = nil;
    activePicker = nil;
    return done;
}
- (void)cancel:(NSString *)error {
    UIDocumentPickerViewController *picker = self.picker;
    SurfaceCompletion done = [self take:picker];
    if (!done) return;
    if (picker.presentingViewController) [picker dismissViewControllerAnimated:NO completion:nil];
    done(nil, error);
}
- (void)documentPickerWasCancelled:(UIDocumentPickerViewController *)controller {
    SurfaceCompletion done = [self take:controller];
    if (done) done(nil, nil);
}
- (void)documentPicker:(UIDocumentPickerViewController *)controller didPickDocumentsAtURLs:(NSArray<NSURL *> *)urls {
    BOOL streaming = self.streaming, multiple = self.multiple;
    NSUInteger limit = self.limit;
    SurfaceCompletion done = [self take:controller];
    if (done) selectedDocuments([urls copy], streaming, multiple, limit, done);
}
@end

static void observeDocumentHost(void) {
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
        [center addObserverForName:UIApplicationDidEnterBackgroundNotification object:nil queue:nil
                        usingBlock:^(NSNotification *note) { [activePicker cancel:nil]; }];
        [center addObserverForName:UIApplicationWillTerminateNotification object:nil queue:nil
                        usingBlock:^(NSNotification *note) {
            [activePicker cancel:@"Document host closed."];
            shutdownDocuments();
        }];
    });
}
#endif

SURFACE_APPLE_PLUGIN(files, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    if (activePicker || activeIO) { done(nil, @"Document picker or stream is busy."); return; }
    if ([op isEqual:@"read"] || [op isEqual:@"close"]) { streamOperation(op, args, done); return; }
    BOOL streaming = [op isEqual:@"open"], multiple = [op isEqual:@"pickMany"];
    if (!multiple && !streaming && ![op isEqual:@"pick"]) { done(nil, @"Invalid document picker operation."); return; }
    NSNumber *limit = multiple ? args[@"limit"] : @1;
    if (!validDocumentLimit(limit)) { done(nil, @"Invalid document limit."); return; }
    UTType *type = documentType(args[@"mimeType"]);
    if (!type) { done(nil, @"Invalid or unsupported MIME type."); return; }
    UIViewController *presenter = surface_apple_presenter();
    if (!presenter) { done(nil, @"Document picker is unavailable."); return; }
    observeDocumentHost();
    SurfaceDocumentPicker *request = activePicker = [SurfaceDocumentPicker new];
    request.completion = done;
    request.limit = limit.unsignedIntegerValue;
    request.multiple = multiple;
    request.streaming = streaming;
    __weak SurfaceDocumentPicker *target = request;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 240 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [target cancel:@"Document picker timed out."];
    });
    @try {
        UIDocumentPickerViewController *picker = [[UIDocumentPickerViewController alloc]
            initForOpeningContentTypes:@[type] asCopy:!streaming];
        request.picker = picker;
        picker.delegate = request;
        picker.allowsMultipleSelection = multiple;
        picker.modalInPresentation = YES;
        [presenter presentViewController:picker animated:YES completion:nil];
        dispatch_async(dispatch_get_main_queue(), ^{
            if (!picker.presentingViewController && presenter.presentedViewController != picker)
                [target cancel:@"Document picker is unavailable."];
        });
    } @catch (NSException *exception) {
        [request cancel:@"Document picker is unavailable."];
    }
#else
    done(nil, @"Document picker is unavailable on tvOS");
#endif
})
