static Reply *enqueue(id job, id seconds, id title) {
    return call(@"schedule", @{@"id":job, @"delaySeconds":seconds, @"title":title, @"body":@"Body Ω"});
}
static Reply *cancelJob(id job) { return call(@"cancel", @{@"id":job}); }
static void deliver(BOOL expire, BOOL success) {
    BGTask *task = [BGTask new];
    scheduler.pending = nil;
    scheduler.launch(task);
    Task handler = task.expirationHandler;
    CHECK(handler && !task.completions);
    if (expire && handler) {
        currentQueue = [NSObject new];
        handler();
        handler();
        currentQueue = mainQueue;
    }
    flush();
    CHECK(task.completions == 1 && task.success == success && !task.expirationHandler);
    if (handler) handler();
    drain();
    CHECK(task.completions == 1 && task.success == success);
}
static void test(void) {
    defaults = [NSMutableDictionary new];
    notifications = [UNUserNotificationCenter new];
    scheduler = [BGTaskScheduler new];
    scheduler.deny = !strcmp(getenv("SURFACE_TEST_VARIANT") ?: "", "registration-denied");
    expect(call(@"drain", @{}), @[]);
    surface_background_start();
    surface_background_start();
    CHECK(scheduler.registrations == 1);
    if (scheduler.deny) {
        CHECK(!scheduler.launch);
        reject(enqueue(@1, @0, @""), @"unavailable");
        CHECK(!scheduler.submissions && !defaults.count);
        defaults[resultsKey] = @[@1, @2];
        expect(call(@"drain", @{}), (@[@1, @2]));
        expect(call(@"drain", @{}), @[]);
        return;
    }
    CHECK(scheduler.launch);
    if (!scheduler.launch) return;
    scheduler.failure = 1;
    reject(enqueue(@12, @0, @"First"), @"schedule");
    CHECK(!defaults[jobsKey] && !scheduler.pending);
    if (failures) return;
    scheduler.failure = 0;
    for (id invalid in @[@0, @-1, @2147483648LL, @YES, @1.5, @"12", NSNull.null]) {
        reject(enqueue(invalid, @3, @""), @"Invalid");
        reject(cancelJob(invalid), @"Invalid");
    }
    for (id invalid in @[@-1, @YES, @0.1, @(NAN), @(INFINITY), @"1", @9223372036854775807LL, NSNull.null])
        reject(enqueue(@1, invalid, @""), @"Invalid");
    reject(enqueue(@3, @1, NSNull.null), @"Invalid");
    reject(call(@"unknown", @{@"id":@11}), @"Invalid");
    CHECK(!defaults[jobsKey] && !scheduler.pending);
    expect(enqueue(@2147483647, @400, @""), @YES);
    NSDate *future = scheduler.pending.earliestBeginDate;
    CHECK(fabs(future.timeIntervalSinceNow - 400) < 5);
    expect(enqueue(@42, @180, @"Old"), @YES);
    CHECK(fabs(scheduler.pending.earliestBeginDate.timeIntervalSinceNow - 180) < 5);
    expect(enqueue(@42, @0, @"Новый"), @YES);
    CHECK([defaults[jobsKey] count] == 2 && scheduler.pending.earliestBeginDate.timeIntervalSinceNow <= 0);
    NSDictionary *snapshot = defaults[jobsKey];
    for (int i = 1; i <= 3; ++i) {
        scheduler.failure = i;
        reject(enqueue(@42, @400, @"Replace"), @"schedule");
        reject(cancelJob(@42), @"schedule");
        CHECK([snapshot isEqual:defaults[jobsKey]]);
    }
    scheduler.failure = 0;
    deliver(YES, NO);
    CHECK([snapshot isEqual:defaults[jobsKey]] && !notifications.adds && scheduler.pending);
    expect(call(@"drain", @{}), @[]);
    deliver(NO, YES);
    CHECK([scheduler.pending.earliestBeginDate isEqual:future] && notifications.adds == 1);
    CHECK([notifications.last.identifier isEqual:[expectedID stringByAppendingString:@"42"]] &&
          [notifications.last.content.title isEqual:@"Новый"] && [notifications.last.content.body isEqual:@"Body Ω"]);
    deliver(NO, YES);
    CHECK(notifications.adds == 1 && [defaults[jobsKey] count] == 1);
    expect(enqueue(@42, @0, @""), @YES);
    deliver(NO, YES);
    CHECK(notifications.adds == 1);
    expect(call(@"drain", @{}), @[@42]);
    expect(call(@"drain", @{}), @[]);
    notifications.failAdd = YES;
    expect(enqueue(@102, @0, @"Unavailable"), @YES);
    scheduler.failure = 2;
    deliver(NO, NO);
    CHECK(!scheduler.pending && [defaults[jobsKey] count] == 1);
    expect(call(@"drain", @{}), @[@102]);
    scheduler.failure = 0;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidBecomeActiveNotification object:nil];
    CHECK([scheduler.pending.earliestBeginDate isEqual:future]);
    CHECK(!notifications.prompts);
    for (int i = 0; i < 2; ++i) expect(cancelJob(@2147483647), @YES);
    CHECK(![defaults[jobsKey] count] && !scheduler.pending && scheduler.cancellations);
    deliver(NO, YES);
    expect(call(@"drain", @{}), @[]);
    defaults[resultsKey] = @[@"bad"];
    reject(call(@"drain", @{}), @"corrupt");
    CHECK([defaults[resultsKey] isEqual:@[@"bad"]]);
    [defaults removeObjectForKey:resultsKey];
    defaults[jobsKey] = @{@"1":@{@"date":@"bad"}};
    reject(enqueue(@7, @1, @""), @"corrupt");
    deliver(NO, NO);
    CHECK([defaults[jobsKey][@"1"][@"date"] isEqual:@"bad"]);
}
