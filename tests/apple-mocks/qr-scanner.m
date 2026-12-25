static Reply *scan(BOOL barcodes) {
    captureAccess = nil;
    return call(@"scan", @{@"includeBarcodes": @(barcodes)});
}
static SurfaceCodeScanner *grant(void) {
    CHECK(captureAccess && [requestedType isEqual:AVMediaTypeVideo]);
    if (!captureAccess) return nil;
    CaptureAccess callback = captureAccess;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{ callback(YES); callback(YES); callback(NO); });
    flush();
    return (id)testWindow.presentedViewController;
}
static void showScanner(SurfaceCodeScanner *scanner) {
    CHECK(scanner && scanner.modalPresentationStyle == UIModalPresentationFullScreen);
    scanner.view = [UIView new];
    [scanner viewDidLoad];
    CHECK(scanner.preview.session == lastSession && scanner.view.layer.child == scanner.preview);
    UIButton *button = (id)scanner.view.child;
    CHECK([button.title isEqual:@"Cancel"] && button.target == scanner && button.action == @selector(cancel));
    UIWindow *window = [UIWindow new];
    UIWindowScene *scene = [UIWindowScene new];
    window.windowScene = scene;
    scanner.view.window = window;
    UIInterfaceOrientation orientations[] = {UIInterfaceOrientationPortrait, UIInterfaceOrientationLandscapeLeft,
        UIInterfaceOrientationPortraitUpsideDown, UIInterfaceOrientationLandscapeRight};
    for (int i = 0; i < 4; ++i) {
        scene.interfaceOrientation = orientations[i];
        [scanner viewDidLayoutSubviews];
        CHECK(scanner.preview.connection.videoRotationAngle == ((i + 1) % 4) * 90);
    }
    [scanner viewDidAppear:YES];
    [scanner viewDidAppear:YES];
}
static void detect(SurfaceCodeScanner *scanner, AVCaptureOutput *output, NSString *type, NSString *message) {
    AVMetadataMachineReadableCodeObject *code = [AVMetadataMachineReadableCodeObject new];
    code.stringValue = message;
    code.type = type;
    [scanner captureOutput:output didOutputMetadataObjects:@[[AVMetadataObject new], code] fromConnection:nil];
}
static void test(void) {
    testWindow = [UIViewController new];
    reject(scan(NO), @"NSCameraUsageDescription");
    purposes = @{@"NSCameraUsageDescription": @"Scan this code"};
    reject(scan(NO), @"camera");
    captureDevice = [AVCaptureDevice new];
    availableCodes = @[@"QR", @"128", @"EAN13", @"other"];
    Reply *r = scan(NO);
    CaptureAccess first = captureAccess;
    CHECK(first);
    if (!first) return;
    first(NO);
    first(YES);
    flush();
    reject(r, @"denied");
    CHECK(!testWindow.presentedViewController);
    if (failures) return;
    drain();
    for (id input in @[@1, @0, @2, @"1", NSNull.null]) reject(call(@"scan", @{@"includeBarcodes":input}), @"Invalid");
    reject(call(@"wrong", @{@"includeBarcodes":@YES}), @"Invalid");
    r = scan(NO);
    CaptureAccess late = captureAccess;
    reject(scan(YES), @"busy");
    fire(240);
    reject(r, @"timed out");
    late(YES);
    flush();
    CHECK(!testWindow.presentedViewController);
    for (int mode = 0; mode < 2; ++mode) {
        r = scan(mode);
        SurfaceCodeScanner *scanner = grant();
        AVCaptureSession *session = lastSession;
        CHECK(session && session.output.delegate == scanner);
        CHECK([session.output.metadataObjectTypes isEqual:(mode ? @[@"QR", @"EAN13", @"128"] : @[@"QR"])]);
        showScanner(scanner);
        flush();
        CHECK(session.running && session.starts == 1 && !r.count);
        detect(scanner, [AVCaptureOutput new], @"QR", @"foreign");
        detect(scanner, session.output, @"QR", @"");
        detect(scanner, session.output, mode ? @"other" : @"128", @"wrong format");
        CHECK(!r.count);
        delayDismissal = YES;
        detect(scanner, session.output, mode ? @"128" : @"QR", @"Привет #1");
        [scanner cancel];
        detect(scanner, session.output, @"QR", @"late");
        flush();
        expect(r, @"Привет #1");
        delayDismissal = NO;
        CHECK(session.stops == 1 && !session.running && !session.output.delegate && !scanner.preview.session);
        CHECK(!testWindow.presentedViewController && scanner.dismissals == 1);
        [scanner viewDidAppear:YES];
        drain();
        CHECK(!session.running && session.starts == 1);
    }
    for (int stage = 0; stage < 3; ++stage) {
        r = scan(NO);
        late = captureAccess;
        SurfaceCodeScanner *scanner = stage ? grant() : nil;
        if (stage == 2) showScanner(scanner);
        [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
        late(YES);
        drain();
        expect(r, nil);
        CHECK(!testWindow.presentedViewController);
        if (stage) CHECK(!lastSession.running && !lastSession.output.delegate && lastSession.starts == 0);
    }
    for (NSString *cause in @[@"timeout", @"cancel", @"interrupt", @"error", @"no-start", @"raise"]) {
        noStart = [cause isEqual:@"no-start"];
        raiseStart = [cause isEqual:@"raise"];
        r = scan(NO);
        SurfaceCodeScanner *scanner = grant();
        showScanner(scanner);
        flush();
        BOOL cancel = [cause isEqual:@"cancel"];
        if (cancel) [scanner cancel];
        else if ([cause isEqual:@"timeout"]) fire(240);
        else if (!noStart && !raiseStart) {
            NSString *notification = [cause isEqual:@"error"] ? AVCaptureSessionRuntimeErrorNotification :
                AVCaptureSessionWasInterruptedNotification;
            [NSNotificationCenter.defaultCenter postNotificationName:notification object:[AVCaptureSession new]];
            flush();
            CHECK(!r.count);
            [NSNotificationCenter.defaultCenter postNotificationName:notification object:lastSession];
        }
        flush();
        if (cancel || [cause isEqual:@"interrupt"]) expect(r, nil);
        else reject(r, [cause isEqual:@"timeout"] ? @"timed out" : @"camera");
        CHECK(!lastSession.output.delegate && !lastSession.running && !testWindow.presentedViewController);
        [scanner cancel];
        drain();
    }
    noStart = raiseStart = NO;
    for (int failure = 0; failure < 7; ++failure) {
        noInput = failure == 0;
        refuseInput = failure == 1;
        refuseOutput = failure == 2;
        availableCodes = failure == 3 ? @[@"128"] : @[@"QR"];
        raiseTypes = failure == 4;
        refusePresentation = failure == 5;
        throwPresentation = failure == 6;
        r = scan(NO);
        grant();
        flush();
        CHECK(r.count == 1 && r.error && !testWindow.presentedViewController && !lastSession.output.delegate);
        drain();
    }
    throwPresentation = NO;
    raisePrompt = YES;
    reject(scan(YES), @"unavailable");
    raisePrompt = NO;
    purposes = @{@"NSCameraUsageDescription":@" \n "};
    reject(scan(NO), @"NSCameraUsageDescription");
    purposes = @{@"NSCameraUsageDescription":@"Test"};
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(scan(YES), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    r = scan(YES);
    [grant() cancel];
    drain();
    expect(r, nil);
}
