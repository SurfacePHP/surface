static void authorize(CLAuthorizationStatus status) {
    latest.authorizationStatus = status;
    [latest.delegate locationManagerDidChangeAuthorization:latest];
}
static CLLocation *position(double lat, double lon, double accuracy) {
    CLLocation *fix = [CLLocation new];
    fix.coordinate = (CLLocationCoordinate2D){lat, lon};
    fix.horizontalAccuracy = accuracy;
    fix.timestamp = [NSDate dateWithTimeIntervalSince1970:1700000000.123];
    return fix;
}
static void interruption(void) {
    Reply *waiting = call(@"current", @{});
    authorize(kCLAuthorizationStatusAuthorizedAlways);
    CLLocationManager *previous = latest;
    id<CLLocationManagerDelegate> old = previous.delegate;
#ifdef SURFACE_TEST_MACOS
    currentQueue = [NSObject new];
    surface_plugin_shutdown();
    surface_plugin_shutdown();
    currentQueue = mainQueue;
    flush();
#else
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
#endif
    expect(waiting, @NO);
    CHECK(!previous.delegate && previous.stops == 1);
    if (previous.delegate) return;
    Reply *retry = call(@"current", @{});
    authorize(kCLAuthorizationStatusAuthorizedAlways);
    [old locationManager:previous didUpdateLocations:@[position(1,2,3)]];
    CHECK(!retry.count);
    [latest.delegate locationManager:latest didFailWithError:problem(1)];
    reject(retry, @"unavailable");
    drain();
    CHECK(previous.stops == 1 && latest.stops == 1);
}

static void test(void) {
    reject(call(@"requestEnable", @{}), @"Unknown location operation");
    reject(call(@"current", @{}), @"usage description");
    CHECK(!latest);
    purposes = @{@"NSLocationWhenInUseUsageDescription": @"One fix for the test", @"NSLocationUsageDescription": @"Test"};
    Reply *denied = call(@"current", @{});
    authorize(kCLAuthorizationStatusNotDetermined);
    authorize(kCLAuthorizationStatusNotDetermined);
    CHECK(latest.prompts == 1 && !latest.requests);
    reject(call(@"current", @{}), @"already active");
    authorize(kCLAuthorizationStatusDenied);
    expect(denied, @NO);
    CHECK(!latest.delegate && !latest.requests);
    drain();
#if TARGET_OS_IOS
    Reply *interrupted = call(@"current", @{});
    authorize(kCLAuthorizationStatusAuthorizedWhenInUse);
    CHECK(latest.requests == 1);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    expect(interrupted, @NO);
    CHECK(!latest.delegate && latest.stops == 1);
    drain();
#endif

    Reply *slow = call(@"current", @{});
    authorize(kCLAuthorizationStatusAuthorizedAlways);
    authorize(kCLAuthorizationStatusAuthorizedAlways);
    CHECK(latest.requests == 1);
    CLLocationManager *previous = latest;
    id<CLLocationManagerDelegate> old = previous.delegate;
    fire(60);
    reject(slow, @"timed out");
    CHECK(!previous.delegate && previous.stops == 1);
    Reply *retry = call(@"current", @{});
    authorize(kCLAuthorizationStatusAuthorizedAlways);
    [old locationManager:previous didFailWithError:problem(4)];
    [old locationManager:previous didUpdateLocations:@[position(1,2,3)]];
    CHECK(!retry.count);
    [latest.delegate locationManager:latest didUpdateLocations:@[position(1, 2, 3), position(52.52, 13.405, 2.75)]];
    expect(retry, @{@"latitude": @52.52, @"longitude": @13.405, @"accuracy": @2.75, @"timestamp": @1700000000123LL});
    CHECK(!latest.delegate && latest.stops == 1);
    Reply *failed = call(@"current", @{});
    authorize(kCLAuthorizationStatusAuthorizedAlways);
    [latest.delegate locationManager:latest didFailWithError:problem(4)];
    reject(failed, @"unavailable");
    CLLocation *noTime = position(1, 2, 3);
    noTime.timestamp = nil;
    for (NSArray *bad in @[@[], @[position(91, 0, 1)], @[position(0, -181, 1)], @[position(NAN, 0, 0)],
                             @[position(1, 2, NAN)], @[position(1, 2, -1)], @[noTime]]) {
        Reply *reply = call(@"current", @{});
        authorize(kCLAuthorizationStatusAuthorizedAlways);
        [latest.delegate locationManager:latest didUpdateLocations:bad];
        reject(reply, @"No location fix");
    }
    drain();
    interruption();
#if TARGET_OS_IOS
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"current", @{}), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
#endif
    purposes = @{@"NSLocationWhenInUseUsageDescription":@" ", @"NSLocationUsageDescription":@" "};
    reject(call(@"current", @{}), @"usage description");
}
