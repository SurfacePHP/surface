static NSString *const sample = @"NDEF Пример 🔒";
static NFCNDEFMessage *textRecord(void) {
    NFCNDEFPayload *text = [NFCNDEFPayload wellKnownTypeTextPayloadWithString:sample locale:NSLocale.currentLocale];
    return [[NFCNDEFMessage alloc] initWithNDEFRecords:@[text]];
}
static Reply *openReader(NSString *op) {
    NFCNDEFReaderSession *previous = readerSession;
    Reply *reply = call(op, [op isEqual:@"write"] ? @{@"text":sample} :
        [op isEqual:@"inspect"] ? @{@"includeId":@NO} : @{});
    CHECK(!reply.count && readerSession != previous && readerSession.beginCount == 1 && readerSession.delegate);
    return reply;
}
static TestTag *tap(void) {
    TestTag *tag = [TestTag new];
    for (int i = 0; i < 2; ++i) [readerSession.delegate readerSession:readerSession didDetectTags:@[tag]];
    CHECK(readerSession.connected && readerSession.connectCount == 1);
    return tag;
}
static void connectTag(void) {
    TagReply connected = readerSession.connected;
    if (!connected) { CHECK(NO); return; }
    dispatch_async(dispatch_get_global_queue(0, 0), ^{
        connected(nil);
        connected(problem(1));
    });
    flush();
}
static void test(void) {
    expect(call(@"available", @{}), @NO);
    reject(call(@"read", @{}), @"unavailable");
    readerAvailable = YES;
    expect(call(@"available", @{}), @YES);
    purposes = @{@"NFCReaderUsageDescription":@"Read the selected test tag"};
    Reply *first = openReader(@"write");
    TestTag *tag = tap();
    readerSession.connected(nil);
    readerSession.connected(nil);
    flush();
    CHECK(tag.queries == 1 && !first.count && tag.query);
    if (tag.query) {
        tag.query(NFCNDEFStatusReadWrite, 4096, nil);
        tag.query(NFCNDEFStatusReadWrite, 4096, nil);
        flush();
        CHECK(tag.writes == 1 && tag.written && !first.count);
        CHECK([tag.message.records.firstObject.text isEqual:sample] && tag.message.records.count == 1);
        if (tag.written) { tag.written(nil); tag.written(problem(3)); }
        flush();
    }
    expect(first, @YES);
    CHECK(readerSession.invalidations == 1);
    if (failures) return;
    drain();
    reject(call(@"unknown", @{}), @"Unknown");
    reject(call(@"requestEnable", @{}), @"iOS");
    reject(call(@"inspect", @{@"includeId":@YES}), @"identifiers");
    for (id v in @[@0, @1, @"false", NSNull.null]) reject(call(@"inspect", @{@"includeId":v}), @"boolean");
    for (id v in @[@1, @"" , @"  \n", NSNull.null, [@"é" stringByPaddingToLength:16001 withString:@"é" startingAtIndex:0]])
        reject(call(@"write", @{@"text":v}), @"Invalid");
    invalidEncoding = YES;
    reject(call(@"write", @{@"text":sample}), @"encoding");
    invalidEncoding = NO;
    for (id value in @[@" \n", @1, NSNull.null]) {
        purposes = @{@"NFCReaderUsageDescription":value};
        reject(call(@"read", @{}), @"NFCReaderUsageDescription");
    }
    purposes = @{@"NFCReaderUsageDescription":@"Read"};
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"read", @{}), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    for (int stage = 0; stage < 4; ++stage) {
        invalidSession = stage == 0;
        throwBegin = stage == 1;
        throwConnect = stage == 2;
        throwWrite = stage == 3;
        Reply *r = call(@"write", @{@"text":sample});
        if (stage >= 2) {
            tag = [TestTag new];
            [readerSession.delegate readerSession:readerSession didDetectTags:@[tag]];
            if (stage == 3) {
                connectTag();
                tag.query(NFCNDEFStatusReadWrite, 100, nil);
                flush();
            }
        }
        CHECK(r.count == 1 && r.error && !r.value && ![r.error containsString:@"Private"]);
        drain();
    }
    throwWrite = NO;
    for (int stage = 0; stage < 4; ++stage) {
        Reply *r = openReader(@"write");
        NFCNDEFReaderSession *old = readerSession;
        id<NFCNDEFReaderSessionDelegate> previous = old.delegate;
        tag = tap();
        if (stage >= 1) connectTag();
        if (stage >= 2) { tag.query(NFCNDEFStatusReadWrite, 1024, nil); flush(); }
        if (!stage) {
            expect(call(@"cancel", @{}), @YES);
            expect(call(@"cancel", @{}), @YES);
        } else if (stage == 1) fire(30);
        else [NSNotificationCenter.defaultCenter postNotificationName:stage == 2
            ? UIApplicationDidEnterBackgroundNotification : UIApplicationWillTerminateNotification object:nil];
        reject(r, stage == 1 ? @"timed out" : @"cancelled");
        CHECK(!r.value && old.invalidations == 1);
        Reply *retry = openReader(@"read");
        [previous readerSession:old didDetectNDEFs:@[textRecord()]];
        [previous readerSession:old didInvalidateWithError:problem(3)];
        old.connected(nil);
        if (tag.query) tag.query(NFCNDEFStatusReadWrite, 4096, nil);
        if (tag.written) tag.written(nil);
        flush();
        CHECK(!retry.count && tag.writes == (stage >= 2 ? 1 : 0) && !tag.reads && old.invalidations == 1);
        [readerSession.delegate readerSession:readerSession didDetectNDEFs:@[textRecord()]];
        expect(retry, sample);
        drain();
    }
    for (int mode = 0; mode < 5; ++mode) {
        Reply *r = openReader(@"write");
        tag = tap();
        connectTag();
        tag.query(mode == 0 ? NFCNDEFStatusReadOnly : NFCNDEFStatusReadWrite,
            mode == 1 ? 1 : textRecord().length, mode == 2 ? problem(3) : nil);
        flush();
        if (mode > 2) {
            CHECK(tag.written && tag.writes == 1);
            tag.written(mode == 3 ? problem(1) : nil);
            flush();
        } else CHECK(!tag.writes);
        if (mode < 4) CHECK(r.count == 1 && r.error && !r.value);
        else expect(r, @YES);
        drain();
    }
    NFCNDEFPayload *url = [NFCNDEFPayload new];
    url.wellKnownTypeURIPayload = [NSURL URLWithString:@"https://example.invalid/fixture"];
    for (NSString *kind in @[@"text", @"empty", @"uri", @"other"]) {
        NSArray *records = [kind isEqual:@"text"] ? @[url, textRecord().records.firstObject] :
            [kind isEqual:@"empty"] ? @[] : [kind isEqual:@"uri"] ? @[url] : @[[NFCNDEFPayload new]];
        NFCNDEFMessage *message = [[NFCNDEFMessage alloc] initWithNDEFRecords:records];
        Reply *inspect = openReader(@"inspect");
        reject(call(@"read", @{}), @"busy");
        tag = tap();
        connectTag();
        CHECK(tag.reads == 1 && tag.read);
        tag.read(message, nil);
        tag.read(nil, problem(3));
        flush();
        expect(inspect, @{@"kind":kind, @"technologies":@[@"Ndef"], @"records":@(records.count),
            @"textBytes":@([kind isEqual:@"text"] ? [sample lengthOfBytesUsingEncoding:NSUTF8StringEncoding] : 0)});
        Reply *read = openReader(@"read");
        [readerSession.delegate readerSession:readerSession didDetectNDEFs:@[message]];
        if ([kind isEqual:@"text"]) expect(read, sample);
        else reject(read, @"No NDEF text");
        drain();
    }
    for (int mode = 0; mode < 7; ++mode) {
        Reply *r = openReader(@"read");
        if (!mode) [readerSession.delegate readerSession:readerSession didInvalidateWithError:problem(3)];
        else if (mode == 1) [readerSession.delegate readerSession:readerSession didDetectTags:@[tag, tag]];
        else if (mode == 2) [readerSession.delegate readerSession:readerSession didDetectNDEFs:@[]];
        else if (mode == 3) { tap(); readerSession.connected(problem(2)); }
        else {
            tag = tap();
            connectTag();
            if (mode == 4) tag.read(nil, nil);
            if (mode == 5) tag.read(textRecord(), problem(4));
            if (mode == 6) { fire(30); tag.read(textRecord(), nil); }
        }
        flush();
        CHECK(r.count == 1 && r.error && !r.value);
        CHECK(readerSession.invalidations == (mode ? 1 : 0));
        drain();
    }
}
