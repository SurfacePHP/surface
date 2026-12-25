#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <CoreNFC/CoreNFC.h>

typedef NS_ENUM(NSUInteger, SurfaceNDEFStep) {
    SurfaceNDEFWaiting, SurfaceNDEFConnecting, SurfaceNDEFReading, SurfaceNDEFChecking, SurfaceNDEFWriting
};

@interface SurfaceNDEF : NSObject <NFCNDEFReaderSessionDelegate>
@property(nonatomic, strong) NFCNDEFReaderSession *session;
@property(nonatomic, copy) SurfaceCompletion pending;
@property(nonatomic, copy) NSString *operation;
@property(nonatomic, strong) NFCNDEFMessage *message;
@property(nonatomic, strong) id<NFCNDEFTag> tag;
@property(nonatomic) SurfaceNDEFStep step;
@end

static SurfaceNDEF *activeReader;

@implementation SurfaceNDEF
- (void)finish:(id)value error:(NSString *)error {
    if (activeReader != self || !self.pending) return;
    SurfaceCompletion done = self.pending;
    NFCNDEFReaderSession *session = self.session;
    self.pending = nil;
    self.session = nil;
    self.tag = nil;
    self.message = nil;
    [NSNotificationCenter.defaultCenter removeObserver:self];
    activeReader = nil;
    // Invalidation may itself invoke the delegate synchronously.
    [session invalidateSession];
    done(error ? nil : value, error);
}
- (void)cancel:(NSNotification *)note {
    [self finish:nil error:@"NFC cancelled"];
}
- (void)readerSession:(NFCNDEFReaderSession *)session didInvalidateWithError:(NSError *)error {
    if (session != self.session) return;
    self.session = nil;
    [self finish:nil error:@"NFC session cancelled or unavailable"];
}
- (void)received:(NFCNDEFMessage *)message {
    if (!message) { [self finish:nil error:@"Cannot read NDEF message"]; return; }
    NSString *kind = message.records.count ? @"other" : @"empty";
    NSString *text = nil;
    for (NFCNDEFPayload *record in message.records) {
        NSLocale *locale = nil;
        text = [record wellKnownTypeTextPayloadWithLocale:&locale];
        if (text) { kind = @"text"; break; }
        if (record.wellKnownTypeURIPayload) kind = @"uri";
    }
    if ([self.operation isEqualToString:@"inspect"]) {
        [self finish:@{@"kind":kind, @"records":@(message.records.count), @"technologies":@[@"Ndef"],
            @"textBytes":@([text lengthOfBytesUsingEncoding:NSUTF8StringEncoding])} error:nil];
    } else [self finish:text error:text ? nil : @"No NDEF text record"];
}
- (void)readerSession:(NFCNDEFReaderSession *)session didDetectNDEFs:(NSArray<NFCNDEFMessage *> *)messages {
    if (session != self.session || self.step != SurfaceNDEFWaiting) return;
    if (self.message) [self finish:nil error:@"Tag cannot be written"];
    else if (messages.count != 1) [self finish:nil error:@"Present one NFC tag"];
    else [self received:messages.firstObject];
}

// Serialize all completions with cancel, invalidation and the deadline.
// The step gate protects the physical write as well as the PHP callback.
- (void)checkWrite {
    self.step = SurfaceNDEFChecking;
    __weak SurfaceNDEF *owner = self;
    [self.tag queryNDEFStatusWithCompletionHandler:^(NFCNDEFStatus status, NSUInteger capacity, NSError *failure) {
        dispatch_async(dispatch_get_main_queue(), ^{
            SurfaceNDEF *reader = owner;
            if (!reader.pending || reader.step != SurfaceNDEFChecking) return;
            if (failure || status != NFCNDEFStatusReadWrite || reader.message.length > capacity) {
                [reader finish:nil error:@"NFC tag unavailable, read-only or too small"];
                return;
            }
            reader.step = SurfaceNDEFWriting;
            @try {
                [reader.tag writeNDEF:reader.message completionHandler:^(NSError *writeError) {
                    dispatch_async(dispatch_get_main_queue(), ^{
                        [owner finish:@YES error:writeError ? @"Cannot write NFC tag" : nil];
                    });
                }];
            } @catch (NSException *exception) {
                [reader finish:nil error:@"Cannot write NFC tag"];
            }
        });
    }];
}
- (void)readTag {
    self.step = SurfaceNDEFReading;
    __weak SurfaceNDEF *owner = self;
    [self.tag readNDEFWithCompletionHandler:^(NFCNDEFMessage *message, NSError *failure) {
        dispatch_async(dispatch_get_main_queue(), ^{
            SurfaceNDEF *reader = owner;
            if (!reader.pending || reader.step != SurfaceNDEFReading) return;
            if (failure) [reader finish:nil error:@"Cannot read NFC tag"];
            else [reader received:message];
        });
    }];
}
- (void)readerSession:(NFCNDEFReaderSession *)session didDetectTags:(NSArray<id<NFCNDEFTag>> *)tags {
    if (session != self.session || self.step != SurfaceNDEFWaiting) return;
    if (tags.count != 1) { [self finish:nil error:@"Present one NFC tag"]; return; }
    self.step = SurfaceNDEFConnecting;
    self.tag = tags.firstObject;
    __weak SurfaceNDEF *owner = self;
    @try {
        [session connectToTag:self.tag completionHandler:^(NSError *error) {
            dispatch_async(dispatch_get_main_queue(), ^{
                SurfaceNDEF *reader = owner;
                if (!reader.pending || reader.step != SurfaceNDEFConnecting) return;
                if (error) { [reader finish:nil error:@"Cannot connect to NFC tag"]; return; }
                @try {
                    if (reader.message) [reader checkWrite];
                    else [reader readTag];
                } @catch (NSException *exception) {
                    [reader finish:nil error:@"NFC transfer unavailable"];
                }
            });
        }];
    } @catch (NSException *exception) {
        [self finish:nil error:@"Cannot connect to NFC tag"];
    }
}
@end
#endif

SURFACE_APPLE_PLUGIN(nfc, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    if ([op isEqualToString:@"available"]) { done(@(NFCNDEFReaderSession.readingAvailable), nil); return; }
    if ([op isEqualToString:@"cancel"]) {
        [activeReader cancel:nil]; done(@YES, nil); return;
    }
    if ([op isEqualToString:@"requestEnable"]) {
        done(nil, @"NFC settings are unavailable on iOS"); return;
    }
    if (!NFCNDEFReaderSession.readingAvailable) { done(nil, @"NFC unavailable"); return; }
    if (activeReader) { done(nil, @"NFC busy"); return; }
    if (UIApplication.sharedApplication.applicationState != UIApplicationStateActive) {
        done(nil, @"NFC requires an active app"); return;
    }
    NSString *purpose = [NSBundle.mainBundle objectForInfoDictionaryKey:@"NFCReaderUsageDescription"];
    if (![purpose isKindOfClass:NSString.class] ||
        ![purpose stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) {
        done(nil, @"NFCReaderUsageDescription is required"); return;
    }
    SurfaceNDEF *reader = [SurfaceNDEF new];
    if ([op isEqualToString:@"write"]) {
        NSString *text = args[@"text"];
        if (![text isKindOfClass:NSString.class] ||
            ![text stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length ||
            [text lengthOfBytesUsingEncoding:NSUTF8StringEncoding] > 32000) {
            done(nil, @"Invalid NDEF text"); return;
        }
        NFCNDEFPayload *record = [NFCNDEFPayload wellKnownTypeTextPayloadWithString:text locale:NSLocale.currentLocale];
        if (!record) { done(nil, @"Invalid NDEF encoding"); return; }
        reader.message = [[NFCNDEFMessage alloc] initWithNDEFRecords:@[record]];
        if (!reader.message) { done(nil, @"Invalid NDEF message"); return; }
    } else if (![op isEqualToString:@"read"] && ![op isEqualToString:@"inspect"]) {
        done(nil, @"Unknown NFC operation"); return;
    } else if ([op isEqualToString:@"inspect"]) {
        NSNumber *include = args[@"includeId"];
        if (![include isKindOfClass:NSNumber.class] || CFGetTypeID((__bridge CFTypeRef)include) != CFBooleanGetTypeID()) {
            done(nil, @"includeId must be a boolean"); return;
        }
        if (include.boolValue) { done(nil, @"NDEF sessions do not expose tag identifiers"); return; }
    }
    reader.operation = op;
    reader.pending = done;
    activeReader = reader;
    __weak SurfaceNDEF *owner = reader;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 30 * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        [owner finish:nil error:@"NFC session timed out"];
    });
    for (NSString *name in @[UIApplicationDidEnterBackgroundNotification, UIApplicationWillTerminateNotification])
        [NSNotificationCenter.defaultCenter addObserver:reader selector:@selector(cancel:) name:name object:nil];
    @try {
        reader.session = [[NFCNDEFReaderSession alloc] initWithDelegate:reader queue:dispatch_get_main_queue()
            invalidateAfterFirstRead:NO];
        if (!reader.session) { [reader finish:nil error:@"NFC reader unavailable"]; return; }
        reader.session.alertMessage = @"Hold your iPhone near the NFC tag.";
        [reader.session beginSession];
    } @catch (NSException *exception) {
        [reader finish:nil error:@"NFC reader unavailable"];
    }
#else
    if ([op isEqual:@"available"]) done(@NO, nil);
    else done(nil, @"NFC is unavailable on tvOS");
#endif
})
