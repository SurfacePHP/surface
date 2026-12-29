#import "SurfaceApplePlugin.h"
#import <ImageIO/ImageIO.h>

static BOOL busy;

static NSString *crop(NSData *data, CGRect rect, NSString **reason) {
    *reason = @"invalid";
    CGImageSourceRef source = CGImageSourceCreateWithData((__bridge CFDataRef)data, NULL);
    if (!source) return nil;
    NSDictionary *props = CFBridgingRelease(CGImageSourceCopyPropertiesAtIndex(source, 0, NULL));
    NSInteger width = [props[(__bridge NSString *)kCGImagePropertyPixelWidth] integerValue];
    NSInteger height = [props[(__bridge NSString *)kCGImagePropertyPixelHeight] integerValue];
    NSString *type = (__bridge NSString *)CGImageSourceGetType(source);
    if ((![type isEqual:@"public.png"] && ![type isEqual:@"public.jpeg"]) ||
        width <= 0 || height <= 0 || width > 8192 || height > 8192 || width * height > 8388608) {
        CFRelease(source); return nil;
    }
    NSDictionary *options = @{(__bridge NSString *)kCGImageSourceCreateThumbnailFromImageAlways: @YES,
        (__bridge NSString *)kCGImageSourceCreateThumbnailWithTransform: @YES,
        (__bridge NSString *)kCGImageSourceThumbnailMaxPixelSize: @(MAX(width, height))};
    CGImageRef image = CGImageSourceCreateThumbnailAtIndex(source, 0, (__bridge CFDictionaryRef)options);
    CFRelease(source);
    if (!image) return nil;
    if (CGRectGetMaxX(rect) > CGImageGetWidth(image) || CGRectGetMaxY(rect) > CGImageGetHeight(image)) {
        CGImageRelease(image); *reason = @"bounds"; return nil;
    }
    CGImageRef part = CGImageCreateWithImageInRect(image, rect);
    CGImageRelease(image);
    if (!part) return nil;
    NSData *png = UIImagePNGRepresentation([UIImage imageWithCGImage:part]);
    CGImageRelease(part);
    return [png base64EncodedStringWithOptions:0];
}

SURFACE_APPLE_PLUGIN(image_cropper, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
    if (busy) { done(nil, @"busy"); return; }
    NSString *encoded = args[@"image"];
    NSInteger x = [args[@"x"] integerValue], y = [args[@"y"] integerValue];
    NSInteger w = [args[@"width"] integerValue], h = [args[@"height"] integerValue];
    if (![op isEqual:@"crop"] || ![encoded isKindOfClass:NSString.class] || encoded.length > 5592408 ||
        x < 0 || y < 0 || x > 8192 || y > 8192 || w <= 0 || h <= 0 || w > 8192 || h > 8192 || w*h > 1048576) {
        done(nil, @"invalid"); return;
    }
    busy = YES;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_USER_INITIATED, 0), ^{
        @autoreleasepool {
            NSData *data = [[NSData alloc] initWithBase64EncodedString:encoded options:0];
            NSString *reason = @"invalid";
            NSString *result = data.length && data.length <= 4194304 ? crop(data, CGRectMake(x, y, w, h), &reason) : nil;
            dispatch_async(dispatch_get_main_queue(), ^{
                busy = NO;
                done(result, result ? nil : reason);
            });
        }
    });
})
