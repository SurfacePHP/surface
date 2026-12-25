static SurfaceCompletion pending;
static int dispatched;

static SurfaceOperation testHandler = ^(NSString *op, NSDictionary *arguments, SurfaceCompletion done) {
    CHECK(currentQueue == mainQueue);
    ++dispatched;
    if ([op isEqual:@"wait"]) { pending = done; return; }
    if ([op isEqual:@"exception"]) [NSException raise:@"Fixture" format:@"Private provider data"];
    if ([op isEqual:@"bad"]) { done([NSObject new], nil); return; }
    if ([op isEqual:@"numbers"]) { done(@[@1, @(INFINITY)], nil); return; }
    if ([op isEqual:@"keys"]) { done(@{@0: @1}, nil); return; }
    if ([op isEqual:@"cycle"]) {
        NSMutableArray *array = [NSMutableArray new];
        [array addObject:@[array]];
        done(array, nil);
        [array removeAllObjects];
        return;
    }
    if ([op isEqual:@"blank"]) { done(nil, @""); return; }
    if ([op isEqual:@"mutate"]) {
        NSMutableDictionary *value = [@{@"state": @"before"} mutableCopy];
        done(value, nil);
        value[@"state"] = @"after";
        return;
    }
    if ([op isEqual:@"null"]) done(nil, nil);
    else if ([op isEqual:@"deny"]) done(nil, @"denied");
    else done(arguments, nil);
    done(@"second response", nil);
};

static NSDictionary *abi(const char *plugin, const char *op, const char *payload) {
    ++calls;
    NSObject *old = currentQueue;
    currentQueue = [NSObject new];
    char *reply = surface_apple_request(plugin, op, payload, testHandler);
    currentQueue = old;
    CHECK(reply);
    if (!reply) return nil;
    ++replies;
    NSData *data = [NSData dataWithBytes:reply length:strlen(reply)];
    free(reply);
    NSDictionary *result = [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL];
    CHECK([result isKindOfClass:NSDictionary.class] && [result[@"ok"] isKindOfClass:NSNumber.class]);
    return result;
}

static NSDictionary *poll(const char *plugin, NSString *handle) {
    NSString *payload = [NSString stringWithFormat:@"{\"request\":\"%@\"}", handle];
    return abi(plugin, "poll", payload.UTF8String);
}

static NSString *submit(const char *op, const char *input) {
    NSDictionary *result = abi("probe_one", op, input);
    NSString *handle = result[@"value"][@"request"];
    CHECK([result[@"ok"] boolValue] && handle.length == 36);
    return handle;
}

static void testPresenter(void) {
    UIApplication *app = UIApplication.sharedApplication;
    CHECK(!surface_apple_presenter());
    UIWindow *window = [UIWindow new];
    UIViewController *root = [UIViewController new];
    window.rootViewController = root;
    app.windows = @[window];
    CHECK(!surface_apple_presenter());
    window.isKeyWindow = YES;
    CHECK(surface_apple_presenter() == root);
    app.applicationState = UIApplicationStateBackground;
    CHECK(!surface_apple_presenter());
    app.applicationState = UIApplicationStateActive;
    UIWindowScene *scene = [UIWindowScene new];
    app.connectedScenes = [NSSet setWithObject:scene];
    scene.windows = @[window];
    scene.activationState = UISceneActivationStateBackground;
    CHECK(!surface_apple_presenter());
    scene.activationState = UISceneActivationStateForegroundActive;
    CHECK(surface_apple_presenter() == root);
    app.applicationState = UIApplicationStateInactive;
    CHECK(!surface_apple_presenter());
    app.applicationState = UIApplicationStateActive;
    window.hidden = YES;
    CHECK(!surface_apple_presenter());
    window.hidden = NO;
    root.presentedViewController = [UIViewController new];
    CHECK(!surface_apple_presenter());
}

static void test(void) {
    testPresenter();
    for (NSString *bad in @[@"", @"{", @"[1]", @"null", @"42", @"\"bad\""])
        CHECK(![abi("probe_one", "echo", bad.UTF8String)[@"ok"] boolValue]);
    CHECK(![abi("probe_one", "poll", "{\"request\":1}")[@"ok"] boolValue]);
    CHECK(![abi("probe_one", "echo", "\xff")[@"ok"] boolValue]);
    CHECK(![abi(NULL, "echo", "{}")[@"ok"] boolValue]);
    CHECK(![abi("probe_one", NULL, "{}")[@"ok"] boolValue]);
    CHECK(![abi("probe_one", "echo", NULL)[@"ok"] boolValue]);
    CHECK(![abi("probe_one", "", "{}")[@"ok"] boolValue]);
    NSString *waiting = submit("wait", "[]");
    CHECK(dispatched == 0);
    CHECK([poll("probe_one", waiting)[@"value"] isEqual:@{@"done": @NO}]);
    flush();
    CHECK(dispatched == 1 && pending);
    pending(@"first", nil);
    pending(nil, @"late");
    CHECK(![poll("probe_two", waiting)[@"ok"] boolValue]);
    CHECK(![poll("probe", [@"_one" stringByAppendingString:waiting])[@"ok"] boolValue]);
    CHECK([poll("probe_one", waiting)[@"value"] isEqual:@{@"done": @YES, @"value": @"first"}]);
    CHECK(![poll("probe_one", waiting)[@"ok"] boolValue]);
    pending(@"late", nil);
    for (NSString *op in @[@"echo", @"null", @"deny", @"blank", @"mutate", @"exception", @"bad",
                            @"numbers", @"keys", @"cycle"]) {
        @try {
            NSString *token = submit(op.UTF8String, "{\"text\":\"Пример Ω\"}");
            flush();
            NSDictionary *reply = poll("probe_one", token);
            if ([op isEqual:@"null"]) CHECK(reply[@"value"][@"value"] == NSNull.null);
            else if ([op isEqual:@"echo"]) CHECK([reply[@"value"][@"value"][@"text"] isEqual:@"Пример Ω"]);
            else if ([op isEqual:@"mutate"]) CHECK([reply[@"value"][@"value"][@"state"] isEqual:@"before"]);
            else {
                CHECK(![reply[@"ok"] boolValue] && [reply[@"error"] length]);
                CHECK(![reply[@"error"] containsString:@"Private"]);
            }
            CHECK(![poll("probe_one", token)[@"ok"] boolValue]);
        } @catch (NSException *exception) { CHECK(!"Provider exception escaped the ABI"); }
    }
    int before = dispatched;
    NSString *first;
    for (int i = 0; i < 256; ++i) {
        NSString *token = submit("wait", "{}");
        if (i == 0) first = token;
    }
    CHECK(![abi("probe_one", "echo", "{}")[@"ok"] boolValue]);
    testUptime += 601;
    flush();
    CHECK(dispatched == before);
    CHECK(![poll("probe_one", first)[@"ok"] boolValue]);
    NSString *retry = submit("echo", "[]");
    flush();
    CHECK([poll("probe_one", retry)[@"value"][@"value"] isEqual:@{}]);
    CHECK(tasks.count == 0);
}
