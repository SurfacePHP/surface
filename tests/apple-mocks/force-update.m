static Reply *minimumBuild(id value) {
    return call(@"check", @{@"minimum":value});
}
static void test(void) {
    reject(minimumBuild(@42), @"positive integer");
    reject(call(@"openStore", @{}), @"SurfaceAppStoreID");
    purposes = @{@"CFBundleVersion":@"42", @"SurfaceAppStoreID":@"1234567890"};
    for (int i = 41; i <= 43; ++i) {
        expect(minimumBuild(@(i)), @{@"installed":@42, @"minimum":@(i), @"required": i > 42 ? @YES : @NO});
    }
    for (id item in @[@0, @-1, @YES, @1.5, @"42", NSNull.null]) reject(minimumBuild(item), @"positive integer");
    Reply *one = call(@"openStore", @{});
    CHECK(urlReply && [openedURL.absoluteString isEqual:@"https://apps.apple.com/app/id1234567890"]);
    if (!urlReply) return;
    URLResult first = urlReply;
    first(YES);
    first(NO);
    flush();
    expect(one, @YES);
    drain();
    Reply *expired = call(@"openStore", @{});
    URLResult late = urlReply;
    fire(15);
    reject(expired, @"timed out");
    if (failures) return;
    Reply *again = call(@"openStore", @{});
    late(YES);
    flush();
    CHECK(!again.count);
    urlReply(NO);
    drain();
    expect(again, @NO);
    throwOpenURL = YES;
    reject(call(@"openStore", @{}), @"unavailable");
    throwOpenURL = NO;
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"openStore", @{}), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    openedURL = nil;
    for (id value in @[@"", @"0", @"-1", @" 1", @"1.2.0", @"42a", @"123/4", @"４２", @"42\n",
                       @"9223372036854775808", @YES, NSNull.null]) {
        purposes = @{@"CFBundleVersion":value, @"SurfaceAppStoreID":value};
        reject(minimumBuild(@1), @"positive integer");
        reject(call(@"openStore", @{}), @"SurfaceAppStoreID");
    }
    CHECK(!openedURL);
    purposes = @{@"CFBundleVersion":@"2000101", @"SurfaceAppStoreID":@"123"};
    expect(minimumBuild(@2000102), @{@"installed":@2000101, @"minimum":@2000102, @"required":@YES});
    Reply *handoff = call(@"openStore", @{});
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    urlReply(YES);
    drain();
    expect(handoff, @YES);
    reject(call(@"unknown", @{}), @"Unknown");
}
