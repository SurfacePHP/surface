#import <AVFoundation/AVFoundation.h>
#import <Quartz/Quartz.h>
#import <ImageIO/ImageIO.h>
#define PLUGIN_ID "camera"
#include "abi.h"
#include "requests.h"

@interface SurfacePicture : NSObject
@property(nonatomic, copy) NSString *token;
@property(nonatomic, weak) NSWindow *host;
@property(nonatomic, strong) IKPictureTaker *sheet;
@property(nonatomic) BOOL full, answered;
@property(nonatomic) uintptr_t generation;
@end
static SurfacePicture *active;
static uintptr_t sequence;

static NSData *encodePicture(NSData *data, BOOL full) {
    CGImageSourceRef src = CGImageSourceCreateWithData((__bridge CFDataRef)data, NULL);
    if (!src) return nil;
    CGImageRef frame = NULL;
    @try {
        NSDictionary *options = @{(__bridge id)kCGImageSourceCreateThumbnailFromImageAlways:@YES,
            (__bridge id)kCGImageSourceThumbnailMaxPixelSize:@640, (__bridge id)kCGImageSourceCreateThumbnailWithTransform:@YES};
        frame = full ? CGImageSourceCreateImageAtIndex(src,0,NULL) :
            CGImageSourceCreateThumbnailAtIndex(src,0,(__bridge CFDictionaryRef)options);
        if (!frame) return nil;
        NSBitmapImageRep *rep = [[NSBitmapImageRep alloc] initWithCGImage:frame];
        NSData *jpeg = [rep representationUsingType:NSBitmapImageFileTypeJPEG properties:@{NSImageCompressionFactor:@0.9}];
        const uint8_t *bytes = jpeg.bytes;
        NSUInteger size = jpeg.length;
        if (size < 4 || bytes[0] != 0xff || bytes[1] != 0xd8 ||
            bytes[size-2] != 0xff || bytes[size-1] != 0xd9) return nil;
        return jpeg;
    } @finally {
        if (frame) CGImageRelease(frame);
        CFRelease(src);
    }
}

@implementation SurfacePicture
- (void)finish:(NSDictionary *)result {
    if (active != self) return;
    NSString *token = self.token;
    NSWindow *host = self.host;
    IKPictureTaker *picker = self.sheet;
    self.sheet = nil;
    active = nil;
    finish_request(token, result);
    if (picker && host && picker.sheetParent == host && host.attachedSheet == picker)
        [host endSheet:picker returnCode:NSModalResponseCancel];
}

- (void)savePhoto:(NSData *)data {
    BOOL full = self.full;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_USER_INITIATED, 0), ^{
        @autoreleasepool {
            NSString *folder = [NSTemporaryDirectory() stringByAppendingPathComponent:NSUUID.UUID.UUIDString];
            NSString *path = [folder stringByAppendingPathComponent:@"photo.jpg"];
            BOOL created = NO, saved = NO;
            @try {
                NSData *jpeg = encodePicture(data, full);
                created = jpeg.length && [NSFileManager.defaultManager createDirectoryAtPath:folder
                    withIntermediateDirectories:NO attributes:@{NSFilePosixPermissions:@0700} error:NULL];
                saved = created && [jpeg writeToFile:path options:NSDataWritingAtomic error:NULL];
            } @catch (NSException *exception) {
                saved = NO;
            }
            dispatch_async(dispatch_get_main_queue(), ^{
                if (active != self || !saved) {
                    if (created) [NSFileManager.defaultManager removeItemAtPath:folder error:NULL];
                    [self finish:failure(@"Cannot save camera photo")];
                } else [self finish:success(path)];
            });
        }
    });
}

// ImageKit uses one shared panel and a delegate that can outlive a request.
// The class stays alive; the opaque context identifies the individual sheet.
+ (void)pictureTakerDidEnd:(IKPictureTaker *)picker returnCode:(NSInteger)code contextInfo:(void *)context {
    SurfacePicture *session = active;
    if (!session || !picker || picker != session.sheet || (uintptr_t)context != session.generation) return;
    session.sheet = nil;
    if (code == NSModalResponseCancel) { [session finish:success(@NO)]; return; }
    @try {
        NSData *data = code == NSModalResponseOK ? picker.outputImage.TIFFRepresentation : nil;
        if (!data.length) { [session finish:failure(@"Missing camera photo")]; return; }
        [session savePhoto:data];
    } @catch (NSException *exception) {
        [session finish:failure(@"Cannot read camera photo")];
    }
}

- (void)present:(BOOL)allowed {
    if (active != self || self.answered) return;
    self.answered = YES;
    if (!allowed) { [self finish:failure(@"Camera access denied")]; return; }
    @try {
        NSWindow *host = self.host;
        IKPictureTaker *picker = IKPictureTaker.pictureTaker;
        if (!host || NSApp.keyWindow != host || host.attachedSheet || !picker || picker.sheetParent) {
            [self finish:failure(@"Camera sheet unavailable")]; return;
        }
        self.sheet = picker;
        [picker setValue:@NO forKey:IKPictureTakerAllowsFileChoosingKey];
        [picker setValue:@YES forKey:IKPictureTakerAllowsVideoCaptureKey];
        [picker setValue:@NO forKey:IKPictureTakerShowRecentPictureKey];
        [picker setValue:@NO forKey:IKPictureTakerUpdateRecentPictureKey];
        [picker beginPictureTakerSheetForWindow:host withDelegate:SurfacePicture.class
            didEndSelector:@selector(pictureTakerDidEnd:returnCode:contextInfo:) contextInfo:(void *)self.generation];
        dispatch_async(dispatch_get_main_queue(), ^{
            if (self.sheet == picker && picker.sheetParent != host && host.attachedSheet != picker)
                [self finish:failure(@"Camera sheet unavailable")];
        });
    } @catch (NSException *exception) {
        [self finish:failure(@"Camera sheet unavailable")];
    }
}
@end

__attribute__((visibility("default"))) void surface_plugin_shutdown(void) {
    if (NSThread.isMainThread) [active finish:failure(@"Camera host closed")];
    else dispatch_async(dispatch_get_main_queue(), ^{ [active finish:failure(@"Camera host closed")]; });
}

static NSDictionary *dispatch(NSString *operation, NSDictionary *payload) {
    if ([operation isEqualToString:@"isAvailable"])
        return success([AVCaptureDevice defaultDeviceWithMediaType:AVMediaTypeVideo] ? @YES : @NO);
    return submit(operation, payload, ^(NSString *token) {
        if (![operation isEqual:@"capture"]) { finish_request(token, failure(@"Unknown camera operation.")); return; }
        if (active) { finish_request(token, failure(@"busy")); return; }
        NSNumber *full = payload[@"fullResolution"];
        if (full && (![full isKindOfClass:NSNumber.class] ||
                CFGetTypeID((__bridge CFTypeRef)full) != CFBooleanGetTypeID())) {
            finish_request(token, failure(@"Invalid camera request")); return;
        }
        NSWindow *host = NSApp.keyWindow;
        if (!host || host.attachedSheet || ![AVCaptureDevice defaultDeviceWithMediaType:AVMediaTypeVideo]) {
            finish_request(token, failure(@"Camera unavailable")); return;
        }
        NSString *reason = [NSBundle.mainBundle objectForInfoDictionaryKey:@"NSCameraUsageDescription"];
        if (![reason isKindOfClass:NSString.class] ||
            ![reason stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
            finish_request(token, failure(@"NSCameraUsageDescription is required")); return;
        }
        SurfacePicture *session = active = [SurfacePicture new];
        session.token = token;
        session.host = host;
        session.full = full.boolValue;
        session.generation = ++sequence;
        __weak SurfacePicture *owner = session;
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 240 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
            [owner finish:failure(@"Camera request timed out")];
        });
        @try {
            [AVCaptureDevice requestAccessForMediaType:AVMediaTypeVideo completionHandler:^(BOOL allowed) {
                dispatch_async(dispatch_get_main_queue(), ^{ [owner present:allowed]; });
            }];
        } @catch (NSException *exception) {
            [session finish:failure(@"Camera permission unavailable")];
        }
    });
}
