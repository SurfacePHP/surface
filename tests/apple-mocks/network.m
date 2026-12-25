static void sendUpdate(PathMonitor *monitor, PathUpdate update, BOOL online, BOOL expensive, unsigned mask) {
    currentQueue = monitor.queue;
    __typeof__(* (nw_path_t)0) path = {online, expensive, mask};
    update(&path);
    currentQueue = mainQueue;
    flush();
}

static void test(void) {
    reject(call(@"unknown", @{}), @"Unknown network operation");
    CHECK(!latest);
#ifdef SURFACE_TEST_MACOS
    Reply *route = call(@"status", @{});
    if (!route.token) {
        CHECK(route.value[@"internet"] == NSNull.null && route.value[@"validated"] == NSNull.null);
        CHECK(!"Network monitoring must leave the PHP worker free to poll");
        return;
    }
    CHECK(![invokeABI(@"poll", @{@"request":route.token})[@"value"][@"done"] boolValue]);
    sendUpdate(latest, latest.update, YES, NO, 1);
    expect(route, @{@"connected": @YES, @"internet": NSNull.null, @"validated": NSNull.null,
        @"metered": NSNull.null, @"expensive": @NO, @"transports": @[@"wifi"]});
    drain();
    latest = nil;
#endif
    failMonitor = YES;
    reject(call(@"status", @{}), @"Cannot monitor");
    failMonitor = NO;
    __weak PathMonitor *old;
    @autoreleasepool {
        Reply *reply = call(@"status", @{});
        old = latest;
        CHECK(!reply.count && latest.started && tasks.count == 1);
        PathUpdate queued = latest.update;
        sendUpdate(latest, queued, YES, YES, 7);
        NSDictionary *expected = @{@"connected": @YES, @"internet": NSNull.null, @"validated": NSNull.null,
            @"metered": NSNull.null, @"expensive": @YES, @"transports": @[@"wifi", @"cellular", @"ethernet"]};
        expect(reply, expected);
        sendUpdate(latest, queued, NO, NO, 0);
        fire(5);
        expect(reply, expected);
        CHECK(latest.cancellations == 1);
        latest = nil;
    }
    CHECK(!old);
    Reply *slow = call(@"status", @{});
    PathMonitor *timedOut = latest;
    PathUpdate late = latest.update;
    fire(5);
    flush();
    reject(slow, @"timed out");
    Reply *retry = call(@"status", @{});
    sendUpdate(timedOut, late, YES, NO, 1);
    reject(slow, @"timed out");
    CHECK(!retry.count && timedOut.cancellations == 1);
    sendUpdate(latest, latest.update, NO, NO, 0);
    drain();
    expect(retry, @{@"connected": @NO, @"internet": NSNull.null, @"validated": NSNull.null,
        @"metered": NSNull.null, @"expensive": @NO, @"transports": @[]});
    CHECK(latest.cancellations == 1);
    Reply *one = call(@"status", @{});
    PathMonitor *a = latest;
    Reply *two = call(@"status", @{});
    PathMonitor *b = latest;
    CHECK(a != b && !one.count && !two.count);
#ifdef SURFACE_TEST_MACOS
#ifdef SURFACE_TEST_SHUTDOWN
    currentQueue = [NSObject new];
    surface_plugin_shutdown();
    surface_plugin_shutdown();
    currentQueue = mainQueue;
#else
    CHECK(!"Missing native shutdown");
#endif
#else
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
    flush();
    CHECK(a.cancellations == 1 && b.cancellations == 1);
    sendUpdate(a, a.update, YES, YES, 1);
    drain();
    reject(one, @"closed");
    reject(two, @"closed");
    Reply *again = call(@"status", @{});
    sendUpdate(latest, latest.update, YES, NO, 4);
    expect(again, @{@"connected": @YES, @"internet": NSNull.null, @"validated": NSNull.null,
        @"metered": NSNull.null, @"expensive": @NO, @"transports": @[@"ethernet"]});
    drain();
}
