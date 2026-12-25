// Keep counts of all Core Graphics ownership transfers across encoder failures.
#ifdef GNUSTEP
typedef const void *CFDictionaryRef;
typedef const void *CFDataRef;
#endif
#define CGImageSourceRef void *
#define CGImageRef void *
#define kCGImageSourceCreateThumbnailFromImageAlways ((__bridge CFTypeRef)@"create")
#define kCGImageSourceThumbnailMaxPixelSize ((__bridge CFTypeRef)@"max")
#define kCGImageSourceCreateThumbnailWithTransform ((__bridge CFTypeRef)@"orient")
#define NSImageCompressionFactor @"quality"
enum { NSBitmapImageFileTypeJPEG = 3 };
static BOOL noSource, noImage, throwImage, failEncoding, throwEncoding, malformed;
static int sources, frames, fullImages, thumbnails, encodes;
static char original, thumbnail, source;
static CGImageSourceRef CGImageSourceCreateWithData(CFDataRef raw, const void *options) {
    CHECK(currentQueue != mainQueue && raw && !options);
    if (noSource) return NULL;
    ++sources;
    return &source;
}
static CGImageRef CGImageSourceCreateImageAtIndex(CGImageSourceRef data, size_t index, CFDictionaryRef options) {
    CHECK(currentQueue != mainQueue && data == &source && index == 0);
    if (noImage) return NULL;
    ++frames;
    ++fullImages;
    return &original;
}
static CGImageRef CGImageSourceCreateThumbnailAtIndex(CGImageSourceRef data, size_t index, CFDictionaryRef options) {
    CHECK(currentQueue != mainQueue && data == &source && index == 0);
    NSDictionary *settings = (__bridge NSDictionary *)options;
    CHECK([settings[@"max"] isEqual:@640] && [settings[@"orient"] boolValue] && [settings[@"create"] boolValue]);
    if (noImage) return NULL;
    ++frames;
    ++thumbnails;
    return &thumbnail;
}
// Resolve the mock object addresses here, even when the production caller
// has a parameter named "source" or "original".
static inline void releaseMockSource(const void *p) {
    CHECK(p == &source && sources > 0);
    --sources;
}
static inline void releaseMockFrame(const void *p) {
    CHECK((p == &thumbnail || p == &original) && frames > 0);
    --frames;
}
#define CFRelease(p) releaseMockSource(p)
#define CGImageRelease(p) releaseMockFrame(p)
@interface NSBitmapImageRep : NSObject
@property(nonatomic) BOOL full;
@end
@implementation NSBitmapImageRep
- (instancetype)initWithCGImage:(CGImageRef)image {
    CHECK(currentQueue != mainQueue && (image == &original || image == &thumbnail));
    if (throwImage) [NSException raise:@"Image" format:@"Bad frame"];
    if ((self = [super init])) self.full = image == &original;
    return self;
}
- (NSData *)representationUsingType:(NSInteger)type properties:(NSDictionary *)properties {
    CHECK(currentQueue != mainQueue && type == NSBitmapImageFileTypeJPEG);
    CHECK([properties[NSImageCompressionFactor] doubleValue] == 0.9);
    ++encodes;
    if (throwEncoding) [NSException raise:@"Encoder" format:@"Private capture data"];
    if (failEncoding) return nil;
    if (malformed) return [@"not a JPEG" dataUsingEncoding:NSUTF8StringEncoding];
    return [NSData dataWithContentsOfFile:self.full ? @"2048x1024.fixture" : @"640x320.fixture"];
}
@end
