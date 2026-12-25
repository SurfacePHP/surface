enum { UIImagePickerControllerSourceTypeCamera = 1 };
#define UIImagePickerControllerOriginalImage @"original"
@class UIImagePickerController;
@protocol UIImagePickerControllerDelegate <NSObject>
- (void)imagePickerControllerDidCancel:(UIImagePickerController *)picker;
- (void)imagePickerController:(UIImagePickerController *)picker didFinishPickingMediaWithInfo:(NSDictionary *)info;
@end
@interface UIImagePickerController : UINavigationController
@property(nonatomic, weak) id<UIImagePickerControllerDelegate, UINavigationControllerDelegate> delegate;
@property(nonatomic) NSInteger sourceType;
@end
static BOOL hasCamera;
@implementation UIImagePickerController
+ (BOOL)isSourceTypeAvailable:(NSInteger)type { return hasCamera && type == UIImagePickerControllerSourceTypeCamera; }
@end
static CGSize rendered, drawn;
static unsigned encodes;
static BOOL failEncoding, throwEncoding;
@interface UIImage : NSObject
@property(nonatomic) CGSize size;
@property(nonatomic) CGFloat scale;
@end
@implementation UIImage
- (void)drawInRect:(CGRect)frame { drawn = frame.size; }
@end

@interface UIGraphicsImageRendererFormat : NSObject
@property(nonatomic) CGFloat scale;
@end
@implementation UIGraphicsImageRendererFormat
+ (instancetype)defaultFormat { return [self new]; }
@end
@interface UIGraphicsImageRendererContext : NSObject
@end
@implementation UIGraphicsImageRendererContext
@end
@interface UIGraphicsImageRenderer : NSObject
@property(nonatomic) CGSize size;
@end
@implementation UIGraphicsImageRenderer
- (instancetype)initWithBounds:(CGRect)bounds {
    if ((self = [super init])) self.size = bounds.size;
    return self;
}
- (instancetype)initWithBounds:(CGRect)bounds format:(UIGraphicsImageRendererFormat *)format {
    return [self initWithSize:bounds.size format:format];
}
- (instancetype)initWithSize:(CGSize)size format:(UIGraphicsImageRendererFormat *)format {
    if (format.scale != 1) return nil;
    if ((self = [super init])) self.size = size;
    return self;
}
- (UIImage *)imageWithActions:(void (^)(UIGraphicsImageRendererContext *))block {
    block([UIGraphicsImageRendererContext new]);
    UIImage *result = [UIImage new];
    result.scale = 1;
    result.size = rendered = self.size;
    return result;
}
@end

#ifdef SURFACE_TEST_SCREENSHOTS
static NSData *UIImagePNGRepresentation(UIImage *image) {
    CHECK(currentQueue != mainQueue && image.size.width == 360 && image.size.height == 760);
    ++encodes;
    if (throwEncoding) [NSException raise:@"Provider" format:@"PNG failed"];
    return failEncoding ? nil : [NSData dataWithContentsOfFile:@"capture.fixture"];
}
#else
static NSData *UIImageJPEGRepresentation(UIImage *image, CGFloat quality) {
    ++encodes;
    if (throwEncoding) [NSException raise:@"Provider" format:@"JPEG failed"];
    if (failEncoding || quality <= 0 || quality > 1) return nil;
    NSString *fixture = [NSString stringWithFormat:@"%.0fx%.0f.fixture", image.size.width, image.size.height];
    return [NSData dataWithContentsOfFile:fixture];
}
#endif
#define NSTemporaryDirectory() NSFileManager.defaultManager.currentDirectoryPath
