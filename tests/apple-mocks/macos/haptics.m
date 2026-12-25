static void test(void) {
    expect(call(@"feedback", @{}), @NO);
    feedback = [NSHapticFeedbackManager new];
    expect(call(@"feedback", @{}), @YES);
    reject(call(@"vibrate", @{@"milliseconds":@30}), @"unsupported");
    reject(call(@"pattern", @{@"timings":@[@1,@2,@3]}), @"unsupported");
    reject(call(@"invalid", @{}), @"Unknown");
    expect(call(@"feedback", @{}), @YES);
    CHECK(feedback.impacts == 2);
    // A worker can restart without collecting its handles. The next
    // worker must eventually be able to issue fresh requests.
    NSDictionary *old;
    for (int i = 0; i < 128; ++i) {
        old = invokeABI(@"feedback", @{})[@"value"];
        CHECK([old[@"request"] length]);
    }
    NSDictionary *full = invokeABI(@"feedback", @{});
    CHECK(![full[@"ok"] boolValue] && [full[@"error"] isEqual:@"busy"]);
    flush();
    CHECK(feedback.impacts == 130);
    testUptime += 599;
    CHECK(![invokeABI(@"feedback", @{})[@"ok"] boolValue]);
    testUptime += 2;
    expect(call(@"feedback", @{}), @YES);
    CHECK(![invokeABI(@"poll", old)[@"ok"] boolValue]);
    CHECK(feedback.impacts == 131);
}
