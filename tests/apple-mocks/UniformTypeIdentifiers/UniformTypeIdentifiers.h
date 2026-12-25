#import <Foundation/Foundation.h>
@interface UTType : NSObject
@property(nonatomic, copy) NSString *preferredMIMEType;
@property(nonatomic) BOOL dynamic;
@end
@implementation UTType
+ (instancetype)typeWithMIMEType:(NSString *)name {
    if (![name containsString:@"/"]) return nil;
    UTType *type = [self new];
    type.preferredMIMEType = name;
    type.dynamic = [name isEqual:@"mock/unsupported"];
    return type;
}
@end
#define UTTypeItem [UTType typeWithMIMEType:@"*/*"]
#define UTTypeImage [UTType typeWithMIMEType:@"image/*"]
#define UTTypeAudio [UTType typeWithMIMEType:@"audio/*"]
#define UTTypeMovie [UTType typeWithMIMEType:@"video/*"]
#define UTTypeText [UTType typeWithMIMEType:@"text/*"]

// Use a controlled byte source to model provider errors, short reads, missing
// metadata and an interrupted security scope independently of the host OS.
#ifdef SURFACE_TEST_DOCUMENTS
#define NSURLContentTypeKey @"contentType"
@interface TestDocument : NSObject
@property(nonatomic, copy) NSData *bytes;
@property(nonatomic, copy) NSString *lastPathComponent;
@property(nonatomic, strong) NSNumber *size;
@property(nonatomic, strong) UTType *type;
@property(nonatomic) BOOL fileURL, scoped, regular, unreadable, fault, raise;
@property(nonatomic) unsigned starts, stops, opens, closes, reads;
@property(nonatomic) NSUInteger maxRead;
@end
@implementation TestDocument
- (BOOL)startAccessingSecurityScopedResource {
    ++self.starts;
    return self.scoped;
}
- (void)stopAccessingSecurityScopedResource {
    CHECK(self.scoped && ++self.stops <= self.starts);
}
- (BOOL)getResourceValue:(id __autoreleasing *)value forKey:(NSString *)key error:(NSError **)error {
    *value = nil;
    if ([key isEqual:NSURLIsRegularFileKey]) *value = @(self.regular);
    if ([key isEqual:NSURLFileSizeKey]) *value = self.size;
    if ([key isEqual:NSURLContentTypeKey]) *value = self.type;
    return *value != nil;
}
@end

@interface TestHandle : NSObject
@property(nonatomic, strong) TestDocument *source;
@property(nonatomic) NSUInteger offset;
@property(nonatomic) BOOL closed;
@end
@implementation TestHandle
+ (instancetype)fileHandleForReadingFromURL:(TestDocument *)url error:(NSError **)error {
    if (url.unreadable) return nil;
    CHECK(currentQueue != mainQueue);
    ++url.opens;
    TestHandle *file = [self new];
    file.source = url;
    return file;
}
- (BOOL)closeAndReturnError:(NSError **)error {
    CHECK(!self.closed);
    self.closed = YES;
    ++self.source.closes;
    return YES;
}
- (void)closeFile { [self closeAndReturnError:NULL]; }
- (NSData *)readDataUpToLength:(NSUInteger)length error:(NSError **)error {
    CHECK(!self.closed && currentQueue != mainQueue && length > 0);
    TestDocument *url = self.source;
    ++url.reads;
    if (url.raise) [NSException raise:@"Provider" format:@"Unreadable document"];
    if (url.fault) { if (error) *error = problem(3); return nil; }
    if (self.offset >= url.bytes.length) return nil;
    NSUInteger count = MIN(length, url.bytes.length - self.offset);
    if (url.maxRead) count = MIN(count, url.maxRead);
    NSData *data = [url.bytes subdataWithRange:NSMakeRange(self.offset, count)];
    self.offset += count;
    return data;
}
@end
#define NSURL TestDocument
#define NSFileHandle TestHandle
#endif
