static Reply *ask(NSString *permission) {
    return call(@"request", @{@"permission":permission});
}
static Reply *statusFor(NSString *permission) {
    return call(@"status", @{@"permission":permission});
}
static void permissionResult(Reply *reply, NSString *name, BOOL allowed) {
    flush();
    expect(reply, @{@"permission":name, @"granted":@(allowed), @"shouldShowRationale":@NO});
}
static void test(void) {
    reject(call(@"request", @{@"permission":@YES}), @"permission");
    reject(ask(@"unrecognized"), @"permission");
    videoStatus = AVAuthorizationStatusAuthorized;
    audioStatus = AVAuthorizationStatusDenied;
    permissionResult(statusFor(@"camera"), @"camera", YES);
    permissionResult(statusFor(@"microphone"), @"microphone", NO);
    videoStatus = audioStatus = AVAuthorizationStatusNotDetermined;
    reject(ask(@"camera"), @"NSCameraUsageDescription");
    purposes = @{@"NSMicrophoneUsageDescription":@"  \n"};
    reject(ask(@"microphone"), @"NSMicrophoneUsageDescription");
    CHECK(!capturePrompts);
    purposes = @{@"NSCameraUsageDescription":@"Camera", @"NSMicrophoneUsageDescription":@"Audio",
                 @"NSContactsUsageDescription":@"Contacts", @"NSLocationUsageDescription":@"Location"};
    Reply *camera = ask(@"camera");
    CHECK([requestedType isEqual:AVMediaTypeVideo] && capturePrompts == 1 && captureAccess);
    if (!captureAccess) return;
    CaptureAccess first = captureAccess;
    reject(ask(@"microphone"), @"in progress");
    CHECK(capturePrompts == 1 && !camera.count);
    permissionResult(statusFor(@"camera"), @"camera", NO);
    first(NO); first(YES);
    permissionResult(camera, @"camera", NO);
    drain();
    Reply *slow = ask(@"microphone");
    CaptureAccess stale = captureAccess;
    CHECK([requestedType isEqual:AVMediaTypeAudio]);
    fire(120);
    reject(slow, @"timed out");
    Reply *retry = ask(@"microphone");
    stale(NO);
    flush();
    CHECK(!retry.count);
    CaptureAccess allowed = captureAccess;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{ allowed(YES); });
    permissionResult(retry, @"microphone", YES);
    CHECK(capturePrompts == 3);
    videoStatus = AVAuthorizationStatusAuthorized;
    permissionResult(ask(@"camera"), @"camera", YES);
    audioStatus = AVAuthorizationStatusRestricted;
    permissionResult(ask(@"microphone"), @"microphone", NO);
    CHECK(capturePrompts == 3);
    drain();

#ifdef SURFACE_TEST_MACOS
    permissionResult(statusFor(@"android.permission.CAMERA"), @"android.permission.CAMERA", YES);
    permissionResult(ask(@"android.permission.RECORD_AUDIO"), @"android.permission.RECORD_AUDIO", NO);
    locationStatus = kCLAuthorizationStatusNotDetermined;
    permissionResult(statusFor(@"location"), @"location", NO);
    CHECK(!latest.prompts && !latest.requests);
    Reply *location = ask(@"location");
    CLLocationManager *old = latest;
    id<CLLocationManagerDelegate> delegate = old.delegate;
    [delegate locationManagerDidChangeAuthorization:old];
    [delegate locationManagerDidChangeAuthorization:old];
    CHECK(old.prompts == 1 && !old.requests && !location.count);
    old.authorizationStatus = kCLAuthorizationStatusDenied;
    [delegate locationManagerDidChangeAuthorization:old];
    permissionResult(location, @"location", NO);
    CHECK(!old.delegate);
    drain();
    NSString *alias = @"android.permission.ACCESS_FINE_LOCATION";
    Reply *again = ask(alias);
    [delegate locationManagerDidChangeAuthorization:old];
    latest.authorizationStatus = kCLAuthorizationStatusAuthorizedAlways;
    [latest.delegate locationManagerDidChangeAuthorization:latest];
    permissionResult(again, alias, YES);
    CHECK(!latest.delegate && !latest.requests);
    drain();
    Reply *stopped = ask(@"location");
    fire(120);
    reject(stopped, @"timed out");
    CHECK(!latest.delegate);
    Reply *closed = ask(@"location");
    currentQueue = [NSObject new];
    surface_plugin_shutdown();
    surface_plugin_shutdown();
    currentQueue = mainQueue;
    flush();
    reject(closed, @"interrupted");
    CHECK(!latest.delegate);
#else
    Reply *background = ask(@"camera");
    permissionResult(background, @"camera", YES);
    videoStatus = AVAuthorizationStatusNotDetermined;
    background = ask(@"camera");
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    captureAccess(YES);
    flush();
    reject(background, @"interrupted");
    contactStatus = CNAuthorizationStatusAuthorized;
    permissionResult(statusFor(@"contacts"), @"contacts", YES);
    contactStatus = CNAuthorizationStatusNotDetermined;
    Reply *contacts = ask(@"contacts");
    CHECK(contactPrompts == 1 && contactAccess);
    if (!contactAccess) return;
    contactAccess(YES, nil);
    contactAccess(NO, problem(1));
    permissionResult(contacts, @"contacts", YES);
    Reply *error = ask(@"contacts");
    contactAccess(NO, problem(1));
    flush();
    reject(error, @"contacts");
    drain();
    notifications = [UNUserNotificationCenter new];
    for (NSInteger i = 0; i <= UNAuthorizationStatusEphemeral; ++i) {
        Reply *read = statusFor(@"notifications");
        UNNotificationSettings *s = [UNNotificationSettings new];
        s.authorizationStatus = i;
        notifications.settings(s);
        notifications.settings(nil);
        permissionResult(read, @"notifications", i >= UNAuthorizationStatusAuthorized);
    }
    CHECK(!notifications.prompts && notifications.reads == 5);
    Reply *prompt = ask(@"notifications");
    notifications.authorization(NO, nil);
    notifications.authorization(YES, nil);
    permissionResult(prompt, @"notifications", NO);
    Reply *missing = statusFor(@"notifications");
    notifications.settings(nil);
    flush();
    reject(missing, @"unavailable");
    drain();
    Reply *unanswered = statusFor(@"notifications");
    fire(120);
    reject(unanswered, @"timed out");
#endif
    videoStatus = AVAuthorizationStatusNotDetermined;
    raisePrompt = YES;
    reject(ask(@"camera"), @"unavailable");
    raisePrompt = NO;
    Reply *last = ask(@"camera");
    captureAccess(YES);
    permissionResult(last, @"camera", YES);
}
