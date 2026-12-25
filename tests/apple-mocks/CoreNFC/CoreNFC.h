// Synthetic NDEF records and a reader with explicitly delivered callbacks.
@class NFCNDEFReaderSession;
typedef NSInteger NFCNDEFStatus;
enum { NFCNDEFStatusNotSupported, NFCNDEFStatusReadWrite, NFCNDEFStatusReadOnly };
static BOOL readerAvailable, invalidEncoding, invalidSession, throwBegin, throwConnect, throwWrite;

@interface NFCNDEFPayload : NSObject
@property(nonatomic, copy) NSString *text;
@property(nonatomic, strong) NSURL *wellKnownTypeURIPayload;
@end
@implementation NFCNDEFPayload
+ (instancetype)wellKnownTypeTextPayloadWithString:(NSString *)text locale:(NSLocale *)locale {
    if (invalidEncoding || !locale) return nil;
    NFCNDEFPayload *record = [self new];
    record.text = text;
    return record;
}
- (NSString *)wellKnownTypeTextPayloadWithLocale:(NSLocale **)locale {
    if (locale) *locale = NSLocale.currentLocale;
    return self.text;
}
@end

@interface NFCNDEFMessage : NSObject
@property(nonatomic, copy) NSArray<NFCNDEFPayload *> *records;
@property(nonatomic) NSUInteger length;
@end
@implementation NFCNDEFMessage
- (instancetype)initWithNDEFRecords:(NSArray<NFCNDEFPayload *> *)records {
    if ((self = [super init])) {
        self.records = records;
        for (NFCNDEFPayload *item in records) self.length += 7 + [item.text lengthOfBytesUsingEncoding:NSUTF8StringEncoding];
    }
    return self;
}
@end

typedef void (^TagReply)(NSError *);
typedef void (^ReadReply)(NFCNDEFMessage *, NSError *);
typedef void (^QueryReply)(NFCNDEFStatus, NSUInteger, NSError *);
@protocol NFCNDEFTag <NSObject>
- (void)readNDEFWithCompletionHandler:(ReadReply)reply;
- (void)queryNDEFStatusWithCompletionHandler:(QueryReply)reply;
- (void)writeNDEF:(NFCNDEFMessage *)message completionHandler:(TagReply)reply;
@end
@interface TestTag : NSObject <NFCNDEFTag>
@property(nonatomic, copy) ReadReply read;
@property(nonatomic, copy) QueryReply query;
@property(nonatomic, copy) TagReply written;
@property(nonatomic, strong) NFCNDEFMessage *message;
@property(nonatomic) unsigned writes, reads, queries;
@end
@implementation TestTag
- (void)readNDEFWithCompletionHandler:(ReadReply)reply {
    CHECK(currentQueue == mainQueue && ++self.reads == 1);
    self.read = reply;
}
- (void)queryNDEFStatusWithCompletionHandler:(QueryReply)reply {
    CHECK(currentQueue == mainQueue && ++self.queries == 1);
    self.query = reply;
}
- (void)writeNDEF:(NFCNDEFMessage *)message completionHandler:(TagReply)reply {
    CHECK(currentQueue == mainQueue && ++self.writes == 1);
    if (throwWrite) [NSException raise:@"Provider" format:@"Private tag details"];
    self.message = message;
    self.written = reply;
}
@end
@protocol NFCNDEFReaderSessionDelegate <NSObject>
- (void)readerSession:(NFCNDEFReaderSession *)session didInvalidateWithError:(NSError *)error;
- (void)readerSession:(NFCNDEFReaderSession *)session didDetectNDEFs:(NSArray<NFCNDEFMessage *> *)messages;
- (void)readerSession:(NFCNDEFReaderSession *)session didDetectTags:(NSArray<id<NFCNDEFTag>> *)tags;
@end
@interface NFCNDEFReaderSession : NSObject
@property(nonatomic, weak) id<NFCNDEFReaderSessionDelegate> delegate;
@property(nonatomic, copy) TagReply connected;
@property(nonatomic, copy) NSString *alertMessage;
@property(nonatomic) unsigned beginCount, connectCount, invalidations;
@end
static NFCNDEFReaderSession *readerSession;
@implementation NFCNDEFReaderSession
+ (BOOL)readingAvailable { return readerAvailable; }
- (instancetype)initWithDelegate:(id)delegate queue:(NSObject *)queue invalidateAfterFirstRead:(BOOL)once {
    CHECK(delegate && queue == mainQueue && !once && readerAvailable);
    if (invalidSession) return nil;
    if ((self = [super init])) {
        self.delegate = delegate;
        readerSession = self;
    }
    return self;
}
- (void)beginSession {
    CHECK(currentQueue == mainQueue && self.alertMessage.length && ++self.beginCount == 1);
    if (throwBegin) [NSException raise:@"Provider" format:@"Cannot begin"];
}
- (void)connectToTag:(id<NFCNDEFTag>)tag completionHandler:(TagReply)reply {
    CHECK(currentQueue == mainQueue && tag && ++self.connectCount == 1);
    if (throwConnect) [NSException raise:@"Provider" format:@"Cannot connect"];
    self.connected = reply;
}
- (void)invalidateSession {
    CHECK(currentQueue == mainQueue && ++self.invalidations == 1);
    [self.delegate readerSession:self didInvalidateWithError:problem(1)];
}
@end
