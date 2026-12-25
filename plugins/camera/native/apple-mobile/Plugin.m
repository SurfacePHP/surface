#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <AVFoundation/AVFoundation.h>
#include <math.h>
#define SURFACE_PRESENTATION SurfaceCameraSheet
#include "presentation.h"

@interface SurfaceCamera : SurfaceCameraSheet <UIImagePickerControllerDelegate, UINavigationControllerDelegate>
@property(nonatomic) BOOL full, answered;
@end

static NSData *encodePhoto(UIImage *photo, BOOL full) {
    CGSize size = photo.size;
    if (!isfinite(size.width) || !isfinite(size.height) || size.width <= 0 || size.height <= 0) return nil;
    CGFloat longest = MAX(size.width, size.height);
    if (!full && longest * photo.scale > 1024) {
        size = CGSizeMake(MAX(1, round(size.width * 1024 / longest)), MAX(1, round(size.height * 1024 / longest)));
        UIGraphicsImageRendererFormat *format = [UIGraphicsImageRendererFormat defaultFormat];
        format.scale = 1;
        UIImage *image = [[[UIGraphicsImageRenderer alloc] initWithSize:size format:format]
            imageWithActions:^(UIGraphicsImageRendererContext *ctx) {
                [photo drawInRect:(CGRect){CGPointZero, size}];
            }];
        return image ? UIImageJPEGRepresentation(image, 0.92) : nil;
    }
    return UIImageJPEGRepresentation(photo, 0.92);
}

@implementation SurfaceCamera
- (void)detach:(UIViewController *)controller {
    ((UIImagePickerController *)controller).delegate = nil;
}
- (void)imagePickerControllerDidCancel:(UIImagePickerController *)picker {
    if (picker && self.sheet == picker) [self finish:@NO error:nil];
}
- (void)imagePickerController:(UIImagePickerController *)picker didFinishPickingMediaWithInfo:(NSDictionary *)info {
    if (!picker || self.sheet != picker || !self.current) return;
    [self closeSheet];
    UIImage *photo = info[UIImagePickerControllerOriginalImage];
    if (![photo isKindOfClass:UIImage.class]) { [self finish:nil error:@"Missing camera photo"]; return; }
    BOOL full = self.full;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_USER_INITIATED, 0), ^{
        @autoreleasepool {
            NSString *path = [NSTemporaryDirectory() stringByAppendingPathComponent:
                [NSUUID.UUID.UUIDString stringByAppendingPathExtension:@"jpg"]];
            BOOL saved = NO;
            @try {
                NSData *data = encodePhoto(photo, full);
                saved = data.length && [data writeToFile:path options:NSDataWritingAtomic error:NULL];
            } @catch (NSException *exception) {
                saved = NO;
            }
            dispatch_async(dispatch_get_main_queue(), ^{
                if (!self.current || !saved) {
                    [NSFileManager.defaultManager removeItemAtPath:path error:NULL];
                    [self finish:nil error:@"Cannot save photo"];
                } else [self finish:path error:nil];
            });
        }
    });
}
@end
#endif

SURFACE_APPLE_PLUGIN(camera, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    BOOL available = [UIImagePickerController isSourceTypeAvailable:UIImagePickerControllerSourceTypeCamera];
    if ([op isEqualToString:@"isAvailable"]) { done(@(available), nil); return; }
    NSNumber *full = args[@"fullResolution"];
    if (![op isEqualToString:@"capture"] || (full && (![full isKindOfClass:NSNumber.class] ||
            CFGetTypeID((__bridge CFTypeRef)full) != CFBooleanGetTypeID()))) {
        done(nil, @"Invalid camera request"); return;
    }
    NSString *reason = [NSBundle.mainBundle objectForInfoDictionaryKey:@"NSCameraUsageDescription"];
    if (!available || ![reason isKindOfClass:NSString.class] ||
        ![reason stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
        done(nil, @"Camera unavailable"); return;
    }
    SurfaceCamera *request = [SurfaceCamera begin:done];
    if (!request) return;
    request.full = full.boolValue;
    request.cancelled = @NO;
    __weak SurfaceCamera *owner = request;
    @try {
        [AVCaptureDevice requestAccessForMediaType:AVMediaTypeVideo completionHandler:^(BOOL granted) {
            dispatch_async(dispatch_get_main_queue(), ^{
                SurfaceCamera *camera = owner;
                if (!camera.current || camera.answered) return;
                camera.answered = YES;
                if (!granted) { [camera finish:nil error:@"Camera access denied"]; return; }
                @try {
                    UIImagePickerController *picker = [UIImagePickerController new];
                    picker.sourceType = UIImagePickerControllerSourceTypeCamera;
                    picker.modalPresentationStyle = UIModalPresentationFullScreen;
                    picker.delegate = camera;
                    [camera present:picker handoff:NO];
                } @catch (NSException *exception) {
                    [camera finish:nil error:@"Camera unavailable"];
                }
            });
        }];
    } @catch (NSException *exception) {
        [request finish:nil error:@"Camera unavailable"];
    }
#else
    if ([op isEqual:@"isAvailable"]) done(@NO, nil);
    else done(nil, @"Camera unavailable on tvOS");
#endif
})
