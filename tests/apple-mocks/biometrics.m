static Reply *authenticate(void) { return call(@"authenticate", @{@"title": @"Unlock test notes"}); }
static void interruption(void) {
    Reply *request = authenticate();
    LAContext *previous = active;
    Authentication late = previous.reply;
    CHECK(late && !previous.invalidations);
    if (!late) return;
#ifdef SURFACE_TEST_MACOS
    currentQueue = [NSObject new];
    surface_plugin_shutdown();
    surface_plugin_shutdown();
    currentQueue = mainQueue;
    flush();
#else
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    reject(authenticate(), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
#endif
    expect(request, @NO);
    CHECK(previous.invalidations == 1 && !previous.reply);
    if (!previous.invalidations) return;
    Reply *retry = authenticate();
    late(YES, nil);
    flush();
    CHECK(!retry.count && !active.invalidations);
    active.reply(YES, nil);
    flush();
    expect(retry, @YES);
    drain();
    CHECK(previous.invalidations == 1 && active.invalidations == 1);
}
static void test(void) {
    expect(call(@"isAvailable", @{}), @NO);
    reject(authenticate(), @"unavailable");
    enabled = YES;
    failAvailability = YES;
    expect(call(@"isAvailable", @{}), @NO);
    reject(authenticate(), @"unavailable");
    failAvailability = NO;
    failEvaluation = YES;
    reject(authenticate(), @"Cannot start");
    CHECK(active.invalidations == 1);
    failEvaluation = NO;
    failInvalidate = YES;
    Reply *detached = authenticate();
    Authentication obsolete = active.reply;
    CHECK(obsolete != nil);
    if (!obsolete) return;
    obsolete(YES, nil);
    flush();
    reject(detached, @"Cannot close");
    failInvalidate = NO;
    Reply *fresh = authenticate();
    obsolete(YES, nil);
    flush();
    CHECK(!fresh.count && !active.invalidations);
    active.reply(NO, problem(LAErrorUserCancel));
    flush();
    expect(fresh, @NO);
    drain();
#ifndef SURFACE_TEST_MACOS
    face = YES;
    reject(authenticate(), @"NSFaceIDUsageDescription");
#endif
    reject(call(@"authenticate", @{@"title": @" "}), @"Invalid");
    reject(call(@"authenticate", @{@"title": @12}), @"Invalid");
    purposes = @{@"NSFaceIDUsageDescription": @"Test purpose"};
    expect(call(@"isAvailable", @{}), @YES);
    Reply *waiting = authenticate();
    LAContext *first = active;
    CHECK([first.reason isEqual:@"Unlock test notes"]);
    Authentication late = first.reply;
    reject(authenticate(), @"in progress");
    CHECK(!waiting.count && active == first);
    drain();
    reject(waiting, @"timed out");
    CHECK(first.invalidations == 1);
    Reply *retry = authenticate();
    Authentication ready = active.reply;
    late(YES, nil);
    flush();
    CHECK(!retry.count && !active.invalidations);
    ready(YES, nil);
    ready(NO, problem(LAErrorAppCancel));
    flush();
    expect(retry, @YES);
    CHECK(active.invalidations == 1);
    face = NO;
    for (NSNumber *number in @[@(LAErrorUserCancel), @(LAErrorUserFallback), @(LAErrorSystemCancel), @(LAErrorAppCancel)]) {
        Reply *reply = authenticate();
        active.reply(NO, problem(number.integerValue));
        flush();
        expect(reply, @NO);
        CHECK(active.invalidations == 1);
    }
    for (NSNumber *code in @[@(LAErrorAuthenticationFailed), @(LAErrorBiometryLockout),
                             @(LAErrorBiometryNotAvailable), @(LAErrorBiometryNotEnrolled)]) {
        Reply *failed = authenticate();
        Authentication old = active.reply;
        old(NO, problem(code.integerValue));
        flush();
        reject(failed, @"authentication failed");
        CHECK(active.invalidations == 1);
        Reply *after = authenticate();
        old(YES, nil);
        flush();
        CHECK(!after.count && !active.invalidations);
        active.reply(YES, nil);
        flush();
        expect(after, @YES);
    }
    drain();
    interruption();
#ifndef SURFACE_TEST_MACOS
    face = YES;
    purposes = @{@"NSFaceIDUsageDescription":@"  \n"};
    reject(authenticate(), @"NSFaceIDUsageDescription");
#endif
}
