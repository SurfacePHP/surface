#import <Foundation/Foundation.h>
#import <UniformTypeIdentifiers/UniformTypeIdentifiers.h>
#import <dispatch/dispatch.h>

typedef void (^DocumentReply)(id value, NSString *error);

// Ownership moves from the main thread to a single worker for each read.
// A timed-out worker must close its own handle, never a later selection.
@interface SurfaceDocumentStream : NSObject
@property(nonatomic, strong) NSFileHandle *file;
@property(nonatomic, strong) NSURL *scope;
@property(nonatomic, copy) NSString *identifier, *mime;
@property(nonatomic, strong) NSNumber *size;
@property(nonatomic) unsigned long long position;
@end

@implementation SurfaceDocumentStream
- (void)close {
    NSFileHandle *file = self.file;
    NSURL *scope = self.scope;
    self.file = nil;
    self.scope = nil;
    @try { [file closeAndReturnError:NULL]; }
    @catch (NSException *exception) { /* The descriptor has already failed. */ }
    @finally { [scope stopAccessingSecurityScopedResource]; }
}
- (NSString *)open:(NSURL *)url {
    if (!url.fileURL) return @"Select a regular document.";
    if ([url startAccessingSecurityScopedResource]) self.scope = url;
    NSNumber *regular = nil;
    if (![url getResourceValue:&regular forKey:NSURLIsRegularFileKey error:NULL] || !regular.boolValue)
        return @"Select a regular document.";
    self.file = [NSFileHandle fileHandleForReadingFromURL:url error:NULL];
    if (!self.file) return @"Cannot open selected document.";
    NSNumber *size = nil;
    UTType *type = nil;
    [url getResourceValue:&size forKey:NSURLFileSizeKey error:NULL];
    [url getResourceValue:&type forKey:NSURLContentTypeKey error:NULL];
    if (size && (![size isKindOfClass:NSNumber.class] || size.longLongValue < 0))
        return @"Cannot open selected document.";
    self.size = size;
    self.mime = type.preferredMIMEType;
    self.identifier = NSUUID.UUID.UUIDString;
    return nil;
}
- (NSData *)read:(NSUInteger)length {
    NSError *error = nil;
    NSData *chunk = [self.file readDataUpToLength:MIN(65536, length) error:&error];
    if (error || chunk.length > MIN(65536, length)) return nil;
    if (self.size) {
        unsigned long long size = self.size.unsignedLongLongValue;
        if (self.position > size || chunk.length > size - self.position ||
            (!chunk.length && self.position != size)) return nil;
    }
    self.position += chunk.length;
    return chunk ?: [NSData data];
}
@end

@interface SurfaceDocumentIO : NSObject
@property(nonatomic, copy) DocumentReply reply;
@property(atomic) BOOL cancelled;
@end
static SurfaceDocumentIO *activeIO;
static SurfaceDocumentStream *openStreamHandle;

@implementation SurfaceDocumentIO
- (void)finish:(id)value error:(NSString *)error keep:(SurfaceDocumentStream *)stream {
    if (activeIO != self) { [stream close]; return; }
    DocumentReply done = self.reply;
    self.reply = nil;
    activeIO = nil;
    if (stream) {
        [openStreamHandle close];
        openStreamHandle = stream;
    }
    done(value, error);
}
- (void)abort:(NSString *)error {
    if (activeIO != self) return;
    self.cancelled = YES;
    [self finish:nil error:error keep:nil];
}
@end

static void shutdownDocuments(void) {
    [activeIO abort:@"Document host closed."];
    [openStreamHandle close];
    openStreamHandle = nil;
}

typedef id (^DocumentWork)(SurfaceDocumentIO *, NSString **);

static void runDocumentIO(SurfaceDocumentStream *stream, DocumentReply reply, DocumentWork work) {
    static dispatch_queue_t queue;
    static dispatch_once_t once;
    dispatch_once(&once, ^{ queue = dispatch_queue_create("dev.surfacephp.files.stream", DISPATCH_QUEUE_SERIAL); });
    SurfaceDocumentIO *job = activeIO = [SurfaceDocumentIO new];
    job.reply = reply;
    __weak SurfaceDocumentIO *target = job;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 30 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [target abort:@"Document operation timed out."];
    });
    dispatch_async(queue, ^{
        @autoreleasepool {
            id value = nil;
            NSString *error = nil;
            @try {
                if (!job.cancelled) value = work(job, &error);
            } @catch (NSException *exception) {
                error = @"Cannot read selected document.";
            }
            if (job.cancelled) { [stream close]; return; }
            if (error) [stream close];
            // Cancellation can race this dispatch. finish: releases the
            // former worker's stream if ownership changed in the meantime.
            dispatch_async(dispatch_get_main_queue(), ^{
                [job finish:value error:error keep:error ? nil : stream];
            });
        }
    });
}

static void streamOperation(NSString *operation, NSDictionary *args, DocumentReply reply) {
    SurfaceDocumentStream *stream = openStreamHandle;
    if (!stream || ![stream.identifier isEqual:args[@"id"]]) {
        reply(nil, @"Document stream is closed or unknown."); return;
    }
    openStreamHandle = nil;
    if ([operation isEqual:@"close"]) {
        [stream close];
        reply(@YES, nil);
        return;
    }
    runDocumentIO(stream, reply, ^id(SurfaceDocumentIO *job, NSString **error) {
        NSData *chunk = [stream read:65536];
        if (!chunk) { *error = @"Cannot read document stream."; return nil; }
        return @{@"base64": [chunk base64EncodedStringWithOptions:0], @"eof": chunk.length == 0 ? @YES : @NO};
    });
}

static void selectedDocuments(NSArray<NSURL *> *urls, BOOL streaming, BOOL multiple,
                              NSUInteger limit, DocumentReply reply) {
    if (!urls.count || urls.count > limit) { reply(nil, @"Invalid number of selected documents."); return; }
    if (streaming) {
        SurfaceDocumentStream *stream = [SurfaceDocumentStream new];
        runDocumentIO(stream, reply, ^id(SurfaceDocumentIO *job, NSString **error) {
            NSURL *url = urls.firstObject;
            *error = [stream open:url];
            if (*error) return nil;
            return @{@"id": stream.identifier, @"name": url.lastPathComponent ?: (id)NSNull.null,
                     @"size": stream.size ?: (id)NSNull.null, @"mimeType": stream.mime ?: (id)NSNull.null};
        });
        return;
    }
    runDocumentIO(nil, reply, ^id(SurfaceDocumentIO *job, NSString **error) {
        NSMutableArray *files = [NSMutableArray array];
        NSUInteger remaining = 1024 * 1024;
        for (NSURL *url in urls) {
            if (job.cancelled) return nil;
            SurfaceDocumentStream *stream = [SurfaceDocumentStream new];
            @try {
                *error = [stream open:url];
                if (*error) return nil;
                NSMutableData *data = [NSMutableData data];
                while (!job.cancelled && data.length <= remaining) {
                    NSData *chunk = [stream read:remaining + 1 - data.length];
                    if (!chunk) { *error = @"Cannot read selected document."; return nil; }
                    if (!chunk.length) break;
                    [data appendData:chunk];
                }
                if (data.length > remaining) { *error = @"Selection exceeds 1 MiB."; return nil; }
                remaining -= data.length;
                [files addObject:@{@"base64": [data base64EncodedStringWithOptions:0], @"size": @(data.length),
                                   @"mimeType": stream.mime ?: (id)NSNull.null}];
            } @finally {
                [stream close];
            }
        }
        return multiple ? files : files.firstObject;
    });
}

static UTType *documentType(NSString *mime) {
    if (![mime isKindOfClass:NSString.class]) return nil;
    NSDictionary *wildcards = @{@"*/*": UTTypeItem, @"image/*": UTTypeImage, @"audio/*": UTTypeAudio,
                                @"video/*": UTTypeMovie, @"text/*": UTTypeText};
    if (wildcards[mime]) return wildcards[mime];
    if ([mime rangeOfString:@"\\A[A-Za-z0-9.+_-]+/[A-Za-z0-9.+_-]+\\z" options:NSRegularExpressionSearch]
        .location == NSNotFound) return nil;
    UTType *type = [UTType typeWithMIMEType:mime];
    return type.dynamic ? nil : type;
}

static BOOL validDocumentLimit(NSNumber *limit) {
    return [limit isKindOfClass:NSNumber.class] &&
        CFGetTypeID((__bridge CFTypeRef)limit) != CFBooleanGetTypeID() &&
        limit.doubleValue == limit.integerValue && limit.integerValue >= 1 && limit.integerValue <= 16;
}
