static Reply *pattern(void) {
    return call(@"pattern", @{@"timings":@[@35, @80, @70], @"amplitude":@45});
}
static void test(void) {
    expect(call(@"feedback", @{}), @NO);
    expect(pattern(), @NO);
    CHECK(!plays && !engines);
    hapticSupport = YES;
    feedbackMissing = YES;
    expect(call(@"feedback", @{}), @NO);
    feedbackMissing = NO;
    expect(call(@"feedback", @{}), @YES);
    CHECK(feedbackCount == 1);
    reject(call(@"other", @{}), @"Invalid");
    for (id invalid in @[@[], @[@1, @2], @[@1.2], @[@YES], @[@0], @[@1001],
                         @[@1000,@1000,@1000,@1000,@999,@1,@1], NSNull.null, @"bad"]) {
        reject(call(@"pattern", @{@"timings":invalid}), @"Invalid");
    }
    for (id bad in @[@NO, @0, @256, @1.5, NSNull.null]) {
        reject(call(@"vibrate", @{@"milliseconds":@30, @"amplitude":bad}), @"Invalid");
    }
    expect(pattern(), @YES);
    CHECK(plays == 1 && played.count == 2 && !engineStops);
    CHECK(played[0].start == 0 && played[0].duration == 0.035 && fabs(played[0].intensity - 45.0 / 255) < 0.0001);
    CHECK(played[1].start == 0.115 && played[1].duration == 0.070);
    CHECK(tasks.count == 1 && tasks[0].delay == 285 * NSEC_PER_MSEC);
    drain();
    CHECK(engines == engineStops);
    expect(call(@"vibrate", @{@"milliseconds":@1000}), @YES);
    CHECK(played.count == 1 && played[0].duration == 1 && played[0].intensity == 1);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    CHECK(engines == engineStops);
    drain();
    CHECK(engines == engineStops);
    for (NSString *failure in @[@"init",@"start",@"pattern",@"player",@"play",@"throw"]) {
        hapticFailure = failure;
        Reply *failed = pattern();
        CHECK(failed.count == 1 && failed.error.length && !failed.value);
        CHECK(engineStops == engines);
    }
    hapticFailure = nil;
    expect(pattern(), @YES);
    CHECK(plays == 3);
    expect(call(@"vibrate", @{@"milliseconds":@500}), @YES);
    CHECK(plays == 4 && engines == engineStops + 1);
    runTask(tasks.firstObject);
    CHECK(engines == engineStops + 1);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    reject(pattern(), @"active");
    CHECK(engines == engineStops);
    drain();
    CHECK(engineStops == engines);
}
