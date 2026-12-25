typedef void (^Selection)(NSArray *);

static TestDocument *sample(NSUInteger count) {
    TestDocument *url = [TestDocument new];
    NSMutableData *data = [NSMutableData dataWithLength:count];
    for (NSUInteger i = 0; i < count; ++i) ((uint8_t *)data.mutableBytes)[i] = i % 251;
    url.bytes = data;
    url.size = @(count);
    url.fileURL = url.regular = url.scoped = YES;
    url.type = [UTType typeWithMIMEType:@"text/plain"];
    url.lastPathComponent = @"Документ.txt";
    return url;
}

static Selection choice(BOOL many, BOOL stream) {
#ifdef SURFACE_TEST_MACOS
    NSOpenPanel *panel = testPanel;
    PanelResponse callback = panel.response;
    CHECK(callback && panel.canChooseFiles && !panel.canChooseDirectories);
    CHECK(panel.allowsMultipleSelection == many && panel.allowedContentTypes.count == 1);
    return ^(NSArray *urls) {
        panel.URLs = urls;
        if (callback) callback(urls ? NSModalResponseOK : NSModalResponseCancel);
    };
#else
    UIDocumentPickerViewController *picker = (id)testWindow.presentedViewController;
    id<UIDocumentPickerDelegate> delegate = picker.delegate;
    CHECK(delegate && picker.types.count == 1 && picker.allowsMultipleSelection == many && picker.copyFiles == !stream);
    return ^(NSArray *urls) {
        if (picker.presentingViewController) [picker dismissViewControllerAnimated:NO completion:nil];
        if (urls) [delegate documentPicker:picker didPickDocumentsAtURLs:urls];
        else [delegate documentPickerWasCancelled:picker];
    };
#endif
}

static Reply *show(NSString *operation) {
    Reply *reply = call(operation, @{@"mimeType": @"text/*", @"limit": @2});
    flush();
    return reply;
}
static Reply *selectFiles(NSString *operation, NSArray *urls) {
    Reply *result = show(operation);
    choice([operation isEqual:@"pickMany"], [operation isEqual:@"open"])(urls);
    flush();
    collect(result);
    return result;
}
static NSString *openStream(TestDocument *url) {
    Reply *handle = selectFiles(@"open", @[url]);
    CHECK(!handle.error && handle.count == 1);
    CHECK([handle.value[@"id"] length] == 36 && [url.lastPathComponent isEqual:handle.value[@"name"]]);
    CHECK([(url.size ?: (id)NSNull.null) isEqual:handle.value[@"size"]]);
    CHECK([(url.type.preferredMIMEType ?: (id)NSNull.null) isEqual:handle.value[@"mimeType"]]);
    CHECK(url.opens == 1 && !url.closes && !url.stops);
    return handle.value[@"id"] ?: @"invalid";
}
static Reply *stream(NSString *op, NSString *key) {
    Reply *result = call(op, @{@"id": key});
    flush();
    return result;
}
static NSDictionary *contents(TestDocument *url) {
    return @{@"base64": [url.bytes base64EncodedStringWithOptions:0], @"size": @(url.bytes.length),
             @"mimeType": url.type.preferredMIMEType ?: (id)NSNull.null};
}
static void released(TestDocument *url) {
    CHECK(url.opens == url.closes && url.stops == (url.scoped ? url.starts : 0));
}
static void selections(void) {
    reject(call(@"pick", @{@"mimeType": @"invalid"}), @"MIME");
    for (NSNumber *number in @[@0, @1.5, @17, @YES]) {
        reject(call(@"pickMany", @{@"mimeType": @"*/*", @"limit": number}), @"limit");
    }
    reject(stream(@"read", @"unknown"), @"unknown");
    Reply *waiting = show(@"pick");
    Selection late = choice(NO, NO);
    reject(show(@"pick"), @"picker");
    late(nil);
    expect(waiting, nil);
    Reply *retry = show(@"pick");
    Selection next = choice(NO, NO);
    TestDocument *old = sample(3);
    late(@[old]);
    flush();
    CHECK(waiting.count == 1 && !retry.count && old.opens == 0);
    reject(show(@"open"), @"picker");
    next(nil);
    expect(retry, nil);
    drain();

    TestDocument *one = sample(17), *two = sample(0);
    one.maxRead = 6;
    two.type = nil;
    two.scoped = NO;
    expect(selectFiles(@"pick", @[one]), contents(one));
    expect(selectFiles(@"pickMany", @[two]), @[contents(two)]);
    expect(selectFiles(@"pickMany", @[one, two]), @[contents(one), contents(two)]);
    reject(selectFiles(@"pickMany", @[one, two, one]), @"number");
    reject(selectFiles(@"pick", @[]), @"number");
    TestDocument *big = sample(1024 * 1024);
    reject(selectFiles(@"pickMany", @[one, big]), @"1 MiB");
    released(one); released(two); released(big);
    TestDocument *broken = sample(10);
    broken.regular = NO;
    reject(selectFiles(@"pick", @[broken]), @"regular");
    broken.regular = YES;
    broken.raise = YES;
    reject(selectFiles(@"pick", @[broken]), @"read");
    broken.raise = NO;
    broken.size = @11;
    reject(selectFiles(@"pick", @[broken]), @"read");
    released(broken);
    drain();
}

static void documents(void) {
    TestDocument *first = sample(65538);
    NSString *key = openStream(first);
    for (NSUInteger i = 0; i < 3; ++i) {
        NSRange part = (NSRange[]){{0, 65536}, {65536, 2}, {65538, 0}}[i];
        NSData *chunk = [first.bytes subdataWithRange:part];
        expect(stream(@"read", key), @{@"base64": [chunk base64EncodedStringWithOptions:0], @"eof": i == 2 ? @YES : @NO});
    }
    expect(stream(@"close", key), @YES);
    reject(stream(@"close", key), @"unknown");
    released(first);

    TestDocument *unknown = sample(0);
    unknown.size = nil;
    unknown.type = nil;
    key = openStream(unknown);
    expect(stream(@"read", key), @{@"base64": @"", @"eof": @YES});
    TestDocument *replacement = sample(1);
    NSString *other = openStream(replacement);
    released(unknown);
    reject(stream(@"read", key), @"unknown");
    replacement.fault = YES;
    reject(stream(@"read", other), @"read");
    reject(stream(@"read", other), @"unknown");
    released(replacement);

    for (NSNumber *size in @[@2, @4]) {
        TestDocument *changed = sample(3);
        changed.size = size;
        key = openStream(changed);
        if (size.intValue == 4) expect(stream(@"read", key), @{@"base64": @"AAEC", @"eof": @NO});
        reject(stream(@"read", key), @"read");
        reject(stream(@"read", key), @"unknown");
        released(changed);
    }
    TestDocument *denied = sample(30);
    denied.unreadable = YES;
    reject(selectFiles(@"open", @[denied]), @"open");
    released(denied);
    drain();
}

static void lifecycle(void) {
    throwPresentation = YES;
    reject(show(@"open"), @"picker");
    throwPresentation = NO;
#ifndef SURFACE_TEST_MACOS
    refusePresentation = YES;
    Reply *ignored = show(@"pick");
    flush();
    reject(ignored, @"unavailable");
    refusePresentation = NO;
#endif
    drain();
    Reply *slow = show(@"open");
    Selection late = choice(NO, YES);
    fire(240);
    reject(slow, @"timed out");
    TestDocument *old = sample(6);
    late(@[old]);
    flush();
    CHECK(!old.opens);
    released(old);
    drain();
    TestDocument *delayed = sample(12);
    slow = show(@"open");
    choice(NO, YES)(@[delayed]);
    fire(30);
    flush();
    reject(slow, @"timed out");
    released(delayed);
    drain();
    TestDocument *racing = sample(14);
    slow = show(@"open");
    choice(NO, YES)(@[racing]);
    // UI times out after the worker has read metadata but before delivery.
    fire(0);
    CHECK(racing.opens == 1 && !racing.closes);
    fire(30);
    flush();
    reject(slow, @"timed out");
    released(racing);
    drain();
    TestDocument *active = sample(8);
    openStream(active);
    Reply *pending = show(@"pick");
    Selection stale = choice(NO, NO);
#ifdef SURFACE_TEST_MACOS
    NSOpenPanel *panel = testPanel;
    currentQueue = [NSObject new];
    surface_plugin_shutdown();
    surface_plugin_shutdown();
    currentQueue = mainQueue;
    flush();
    CHECK(panel.cancellations == 1);
    reject(pending, @"closed");
#else
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    expect(pending, nil);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
    released(active);
    stale(@[old]);
    drain();
    CHECK(!old.opens && pending.count == 1);
    expect(selectFiles(@"pick", nil), nil);
    drain();
}

static void test(void) {
#ifndef SURFACE_TEST_MACOS
    reject(show(@"open"), @"unavailable");
    testWindow = [UIViewController new];
#endif
#ifdef SURFACE_TEST_MACOS
    Reply *first = show(@"open");
    if (!first.token) { reject(first, @"expected a worker-safe handle"); return; }
    CHECK(![invokeABI(@"poll", @{@"request":first.token})[@"value"][@"done"] boolValue]);
    choice(NO, YES)(nil);
    expect(first, nil);
    drain();
#endif
    selections();
    documents();
    lifecycle();
}
