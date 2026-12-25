static NSString *const recordKey = @"Пример Ω";
static NSString *const sample = @"synthetic\0данные🔒";

static Reply *storage(NSString *op, id key, id value) {
    Reply *reply = call(op, value ? @{@"key":key, @"value":value} : @{@"key":key});
    flush();
    collect(reply);
    return reply;
}
static void denied(Reply *reply) {
    CHECK(reply.count == 1 && !reply.value && reply.error.length);
    CHECK(![reply.error containsString:@"synthetic"] && ![reply.error containsString:recordKey]);
    CHECK(![reply.error containsString:@"Private"]);
}
static void test(void) {
    store = [NSMutableDictionary new];
    for (id key in @[@"", NSNull.null, @1, [@"x" stringByPaddingToLength:257 withString:@"x" startingAtIndex:0]])
        denied(storage(@"get", key, nil));
    for (id value in @[@0, NSNull.null, [@"x" stringByPaddingToLength:65537 withString:@"x" startingAtIndex:0]])
        denied(storage(@"set", recordKey, value));
    denied(storage(@"unknown", recordKey, nil));
    CHECK(!keychainCalls);
    expect(storage(@"get", recordKey, nil), nil);
    expect(storage(@"set", recordKey, @""), @YES);
    expect(storage(@"get", recordKey, nil), @"");
    expect(storage(@"set", recordKey, sample), @YES);
    expect(storage(@"get", recordKey, nil), sample);
    CHECK(store.count == 1);
    collision = YES;
    expect(storage(@"set", @"other", sample), @YES);
    collision = NO;
    expect(storage(@"get", @"other", nil), sample);
    CHECK(store.count == 2);
    if (failures) return;
#ifdef SURFACE_TEST_MACOS
    processEnv = @{@"SURFACE_APP_ID":@"dev.surfacephp.separate"};
    expect(storage(@"get", recordKey, nil), nil);
    expect(storage(@"set", recordKey, @"isolated"), @YES);
    processEnv = nil;
    expect(storage(@"get", recordKey, nil), sample);
    processEnv = @{@"SURFACE_APP_ID":@""};
    denied(storage(@"get", recordKey, nil));
    processEnv = nil;
#endif
    locked = YES;
    denied(storage(@"get", recordKey, nil));
    denied(storage(@"delete", recordKey, nil));
    denied(storage(@"set", recordKey, @"blocked"));
    locked = NO;
    expect(storage(@"get", recordKey, nil), sample);
    NSInteger count = store.count;
    for (int n = 0; n < 3; ++n) {
        malformed = n == 0;
        noData = n == 1;
        raiseKeychain = n == 2;
        denied(storage(@"get", recordKey, nil));
    }
    raiseKeychain = NO;
    CHECK((NSInteger)store.count == count);
    expect(storage(@"get", recordKey, nil), sample);
    NSString *key = [[store allKeys] filteredArrayUsingPredicate:
        [NSPredicate predicateWithFormat:@"SELF ENDSWITH %@", @":other"]].firstObject;
    NSData *bad = [NSData dataWithBytes:"\xff" length:1];
    store[key] = bad;
    denied(storage(@"get", @"other", nil));
    CHECK([store[key] isEqual:bad]);
    expect(storage(@"delete", @"other", nil), @YES);
    expect(storage(@"delete", @"other", nil), @YES);
    expect(storage(@"get", @"other", nil), nil);
    drain();
#ifdef SURFACE_TEST_MACOS
    unsigned before = keychainCalls;
    for (int n = 0; n < 3; ++n) {
        NSDictionary *result = invokeABI(@"set", @{@"key":recordKey, @"value":@"too late"});
        Reply *pending = [Reply new];
        ++calls;
        pending.token = result[@"value"][@"request"];
        CHECK(pending.token.length);
        fire(0);
        if (n == 2) fire(0);
        if (n == 0) {
            surface_plugin_shutdown();
            surface_plugin_shutdown();
            reject(pending, @"closed");
        } else {
            fire(30);
            reject(pending, @"timed out");
        }
        drain();
        CHECK(keychainCalls == before + (n == 2 ? 1 : 0));
    }
    expect(storage(@"get", recordKey, nil), @"too late");
#else
    unsigned before = keychainCalls;
    Reply *queued = call(@"set", @{@"key":recordKey, @"value":@"too late"});
    CHECK(!queued.count && keychainCalls == before);
    fire(30);
    flush();
    reject(queued, @"timed out");
    CHECK(keychainCalls == before);
    expect(storage(@"get", recordKey, nil), sample);
    drain();
    Reply *started = call(@"get", @{@"key":recordKey});
    fire(0);
    fire(30);
    reject(started, @"timed out");
    drain();
    CHECK(started.count == 1);
    Reply *abandoned = call(@"delete", @{@"key":recordKey});
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    drain();
    reject(abandoned, @"closed");
    expect(storage(@"get", recordKey, nil), sample);
#endif
    expect(storage(@"delete", recordKey, nil), @YES);
    expect(storage(@"get", recordKey, nil), nil);
}
