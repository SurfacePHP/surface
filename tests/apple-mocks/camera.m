static Reply *capturePhoto(BOOL full) {
    return call(@"capture", full ? @{@"fullResolution":@YES} : @{});
}
static UIImagePickerController *grantCamera(void) {
    CHECK(captureAccess && [requestedType isEqual:AVMediaTypeVideo]);
    if (!captureAccess) return nil;
    CaptureAccess reply = captureAccess;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{ reply(YES); reply(NO); });
    flush();
    UIImagePickerController *picker = (id)testWindow.presentedViewController;
    CHECK(picker.sourceType == UIImagePickerControllerSourceTypeCamera && picker.delegate);
    return picker;
}
static NSDictionary *cameraImage(void) {
    UIImage *photo = [UIImage new];
    photo.size = CGSizeMake(2048, 1024);
    photo.scale = 1;
    return @{ UIImagePickerControllerOriginalImage: photo };
}
static NSArray *captures(void) {
    return [[NSFileManager.defaultManager contentsOfDirectoryAtPath:NSTemporaryDirectory() error:NULL]
            pathsMatchingExtensions:@[@"jpg"]];
}
static void test(void) {
    expect(call(@"isAvailable", @{}), @NO);
    reject(capturePhoto(NO), @"unavailable");
    hasCamera = YES;
    testWindow = [UIViewController new];
    expect(call(@"isAvailable", @{}), @YES);
    reject(capturePhoto(NO), @"Camera");
    purposes = @{@"NSCameraUsageDescription":@"Take a synthetic photo"};
    reject(call(@"capture", @{@"fullResolution":@"yes"}), @"Invalid");
    Reply *denied = capturePhoto(NO);
    CHECK(captureAccess && capturePrompts == 1);
    if (!captureAccess) return;
    CaptureAccess first = captureAccess;
    first(NO);
    first(YES);
    flush();
    reject(denied, @"denied");
    CHECK(!testWindow.presentedViewController);
    if (testWindow.presentedViewController) return;
    drain();
    reject(call(@"capture", @{@"fullResolution":@1}), @"Invalid");
    Reply *noAnswer = capturePhoto(NO);
    CaptureAccess late = captureAccess;
    reject(capturePhoto(YES), @"busy");
    fire(240);
    reject(noAnswer, @"timed out");
    Reply *next = capturePhoto(YES);
    late(YES);
    flush();
    CHECK(!testWindow.presentedViewController && !next.count);
    UIImagePickerController *picker = grantCamera();
    id<UIImagePickerControllerDelegate> old = picker.delegate;
    [old imagePickerControllerDidCancel:[UIImagePickerController new]];
    CHECK(!next.count && picker.delegate);
    delayDismissal = YES;
    [old imagePickerControllerDidCancel:picker];
    [old imagePickerControllerDidCancel:picker];
    flush();
    expect(next, @NO);
    CHECK(!picker.delegate && picker.dismissals == 1);
    delayDismissal = NO;
    for (NSNumber *mode in @[@NO, @YES]) {
        Reply *request = capturePhoto(mode.boolValue);
        [old imagePickerController:picker didFinishPickingMediaWithInfo:cameraImage()];
        CHECK(!request.count && !testWindow.presentedViewController);
        picker = grantCamera();
        old = picker.delegate;
        unsigned before = encodes;
        [old imagePickerController:picker didFinishPickingMediaWithInfo:cameraImage()];
        [old imagePickerController:picker didFinishPickingMediaWithInfo:cameraImage()];
        [old imagePickerControllerDidCancel:picker];
        flush();
        CHECK(encodes == before + 1 && picker.dismissals == 1 && !picker.delegate);
        CHECK(request.count == 1 && !request.error && [request.value isKindOfClass:NSString.class]);
        NSString *path = request.value;
        if (!path) return;
        CHECK([path.stringByDeletingLastPathComponent isEqual:NSTemporaryDirectory()] && [path.pathExtension isEqual:@"jpg"]);
        NSData *bytes = [NSData dataWithContentsOfFile:path];
        CHECK(bytes.length > 500 && [bytes isEqual:[NSData dataWithContentsOfFile:
            mode.boolValue ? @"2048x1024.fixture" : @"1024x512.fixture"]]);
        if (!mode.boolValue) CHECK(drawn.width == 1024 && drawn.height == 512 &&
                                   rendered.width == 1024 && rendered.height == 512);
        CHECK(captures().count == 1 && [NSFileManager.defaultManager removeItemAtPath:path error:NULL]);
    }
    for (NSString *failure in @[@"empty", @"invalid", @"encode", @"exception"]) {
        Reply *request = capturePhoto(NO);
        picker = grantCamera();
        failEncoding = [failure isEqual:@"encode"];
        throwEncoding = [failure isEqual:@"exception"];
        NSDictionary *info = [failure isEqual:@"empty"] ? @{} : [failure isEqual:@"invalid"] ?
            @{UIImagePickerControllerOriginalImage:@"not a photo"} : cameraImage();
        [picker.delegate imagePickerController:picker didFinishPickingMediaWithInfo:info];
        flush();
        reject(request, @"photo");
        CHECK(!captures().count && !testWindow.presentedViewController && !picker.delegate);
        failEncoding = throwEncoding = NO;
    }
    drain();
    for (NSString *failure in @[@"refuse", @"throw"]) {
        refusePresentation = [failure isEqual:@"refuse"];
        throwPresentation = !refusePresentation;
        Reply *request = capturePhoto(NO);
        captureAccess(YES);
        flush();
        reject(request, @"unavailable");
        CHECK(!testWindow.presentedViewController);
    }
    refusePresentation = throwPresentation = NO;
    raisePrompt = YES;
    reject(capturePhoto(NO), @"unavailable");
    raisePrompt = NO;
    drain();
    Reply *timeout = capturePhoto(NO);
    picker = grantCamera();
    old = picker.delegate;
    fire(240);
    reject(timeout, @"timed out");
    CHECK(!picker.delegate && !testWindow.presentedViewController);
    [old imagePickerController:picker didFinishPickingMediaWithInfo:cameraImage()];
    flush();
    CHECK(!captures().count);
    for (int stage = 0; stage < 3; stage++) {
        Reply *request = capturePhoto(NO);
        late = captureAccess;
        if (stage) picker = grantCamera();
        if (stage == 2) [picker.delegate imagePickerController:picker didFinishPickingMediaWithInfo:cameraImage()];
        [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
        late(YES);
        flush();
        expect(request, @NO);
        CHECK(!captures().count && !testWindow.presentedViewController && !picker.delegate);
        drain();
    }
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(capturePhoto(NO), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    purposes = @{@"NSCameraUsageDescription":@"    "};
    reject(capturePhoto(NO), @"Camera");
}
