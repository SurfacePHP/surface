static void recorded(UIScreen *screen, BOOL value) {
    screen.captured = value;
    [NSNotificationCenter.defaultCenter postNotificationName:UIScreenCapturedDidChangeNotification object:screen];
    flush();
}
static Reply *capture(void) { return call(@"capture", @{}); }
static NSArray *savedPNGs(void) {
    return [[NSFileManager.defaultManager contentsOfDirectoryAtPath:NSTemporaryDirectory() error:NULL]
        pathsMatchingExtensions:@[@"png"]];
}
static void test(void) {
    expect(call(@"isProtected", @{}), @NO);
    reject(call(@"protect", @{@"enabled":@YES}), @"cannot block");
    reject(call(@"other", @{}), @"Unknown");
    reject(capture(), @"window");
    reject(call(@"watchRecording", @{}), @"screen");
    reject(call(@"nextRecordingChange", @{}), @"watchRecording");
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    UIWindow *window = [UIWindow new];
    testWindow.view.window = window;
    UIScreen *screen = window.screen = [UIScreen new];
    reject(capture(), @"window");
    window.bounds = CGRectMake(0, 0, 360, 760);
    screen.scale = 20;
    reject(capture(), @"window");
    screen.scale = 1;
    Reply *first = capture();
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    drain();
    reject(first, @"interrupted");
    CHECK(!savedPNGs().count);
    if (failures) return;
    expect(call(@"watchRecording", @{}), @NO);
    recorded(screen, YES);
    recorded(screen, YES);
    expect(call(@"watchRecording", @{}), @YES);
    recorded([UIScreen new], YES);
    expect(call(@"nextRecordingChange", @{}), @YES);
    expect(call(@"nextRecordingChange", @{}), nil);
    for (int n = 0; n < 35; ++n) recorded(screen, n % 2);
    for (int n = 3; n < 35; ++n) expect(call(@"nextRecordingChange", @{}), n % 2 != 0 ? @YES : @NO);
    expect(call(@"nextRecordingChange", @{}), nil);
    recorded(screen, YES);
    UIScreen *replacement = window.screen = [UIScreen new];
    expect(call(@"watchRecording", @{}), @NO);
    recorded(screen, NO);
    expect(call(@"nextRecordingChange", @{}), nil);
    // The host may not deliver a notification while suspended.
    replacement.captured = YES;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidBecomeActiveNotification object:nil];
    expect(call(@"nextRecordingChange", @{}), @YES);
    expect(call(@"watchRecording", @{}), @YES);
    expect(call(@"nextRecordingChange", @{}), nil);
    for (int n = 0; n < 2; ++n) expect(call(@"stopWatching", @{}), @YES);
    recorded(replacement, NO);
    reject(call(@"nextRecordingChange", @{}), @"watchRecording");
    for (int n = 0; n < 4; ++n) {
        drawFails = n == 0;
        drawRaises = n == 1;
        failEncoding = n == 2;
        throwEncoding = n == 3;
        Reply *failed = capture();
        flush();
        reject(failed, @"capture");
        CHECK(!savedPNGs().count);
    }
    drawFails = drawRaises = failEncoding = throwEncoding = NO;
    drain();
    Reply *timeout = capture();
    reject(capture(), @"busy");
    fire(30);
    reject(timeout, @"timed out");
    Reply *retry = capture();
    drain();
    CHECK(retry.count == 1 && !retry.error && [retry.value isKindOfClass:NSString.class] && savedPNGs().count == 1);
    if (!retry.value) return;
    NSString *path = retry.value;
    CHECK([path.stringByDeletingLastPathComponent isEqual:NSTemporaryDirectory()] && [path.pathExtension isEqual:@"png"]);
    NSData *bytes = [NSData dataWithContentsOfFile:path];
    CHECK(bytes.length && [bytes isEqual:[NSData dataWithContentsOfFile:@"capture.fixture"]]);
    CHECK([NSFileManager.defaultManager removeItemAtPath:path error:NULL]);
    Reply *cancelled = capture();
    fire(0); // Encoding finished; main queue has not delivered the result yet.
    CHECK(savedPNGs().count == 1 && !cancelled.count);
    expect(call(@"watchRecording", @{}), @NO);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
    drain();
    reject(cancelled, @"interrupted");
    reject(call(@"nextRecordingChange", @{}), @"watchRecording");
    CHECK(!savedPNGs().count);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(capture(), @"window");
    reject(call(@"watchRecording", @{}), @"screen");
}
