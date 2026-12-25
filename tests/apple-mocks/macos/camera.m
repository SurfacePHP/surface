static Reply *photo(BOOL full) {
    return call(@"capture", full ? @{@"fullResolution":@YES} : @{});
}
static void grant(void) {
    unsigned before = sessions;
    CaptureAccess access = captureAccess;
    CHECK(access && [requestedType isEqual:AVMediaTypeVideo]);
    if (!access) return;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{ access(YES); access(NO); access(YES); });
    flush();
    CHECK(sessions == before + 1 && taker.sheetParent == NSApp.keyWindow && endPicture);
}
static NSArray *folders(void) {
    NSFileManager *fs = NSFileManager.defaultManager;
    NSMutableArray *result = [NSMutableArray new];
    for (NSString *file in [fs contentsOfDirectoryAtPath:NSTemporaryDirectory() error:NULL]) {
        BOOL directory = NO;
        if ([fs fileExistsAtPath:file isDirectory:&directory] && directory) [result addObject:file];
    }
    return result;
}
static void test(void) {
    NSApp = [NSApplication new];
    NSApp.keyWindow = [NSWindow new];
    taker = [IKPictureTaker new];
    taker.allowFiles = taker.showRecent = taker.updateRecent = YES;
    expect(call(@"isAvailable", @{}), @NO);
    captureDevice = [AVCaptureDevice new];
    expect(call(@"isAvailable", @{}), @YES);
    purposes = @{@"NSCameraUsageDescription":@"Take a test photo"};
    Reply *r = photo(NO);
    CHECK(r.token && captureAccess && !r.count && capturePrompts == 1);
    if (!captureAccess) return;
    CaptureAccess first = captureAccess;
    first(NO);
    first(YES);
    flush();
    reject(r, @"denied");
    CHECK(!sessions && !taker.sheetParent);
    if (failures) return;
    drain();
    for (id bad in @[@1, @0, NSNull.null, @"true", @[]])
        reject(call(@"capture", @{@"fullResolution":bad}), @"Invalid");
    reject(call(@"unknown", @{}), @"Unknown");
    captureDevice = nil;
    reject(photo(NO), @"unavailable");
    captureDevice = [AVCaptureDevice new];
    NSWindow *window = NSApp.keyWindow;
    NSApp.keyWindow = nil;
    reject(photo(NO), @"unavailable");
    NSApp.keyWindow = window;
    purposes = @{};
    reject(photo(NO), @"NSCameraUsageDescription");
    purposes = @{@"NSCameraUsageDescription":@" \n "};
    reject(photo(NO), @"NSCameraUsageDescription");
    purposes = @{@"NSCameraUsageDescription":@"Test"};
    raisePrompt = YES;
    reject(photo(NO), @"unavailable");
    raisePrompt = NO;
    for (int i = 0; i < 5; i++) {
        throwPresentation = i == 0;
        refuseSheet = i == 1;
        IKPictureTaker *saved = taker;
        if (i == 2) taker = nil;
        r = photo(NO);
        if (i == 3) NSApp.keyWindow = [NSWindow new];
        if (i == 4) window.attachedSheet = [NSWindow new];
        captureAccess(YES);
        flush();
        reject(r, @"unavailable");
        CHECK(!saved.sheetParent && !sessions);
        taker = saved;
        NSApp.keyWindow = window;
        window.attachedSheet = nil;
    }
    throwPresentation = refuseSheet = NO;
    drain();
    r = photo(NO);
    CaptureAccess late = captureAccess;
    reject(photo(YES), @"busy");
    fire(240);
    reject(r, @"timed out");
    r = photo(YES);
    late(YES);
    flush();
    CHECK(!sessions && !r.count);
    grant();
    PictureEnd stale = endPicture;
    fire(240);
    reject(r, @"timed out");
    CHECK(window.ended == 1 && !window.attachedSheet);
    r = photo(NO);
    grant();
    stale(NSModalResponseOK);
    flush();
    CHECK(!r.count && !encodes && window.attachedSheet == taker);
    respondToPicture(NSModalResponseCancel);
    endPicture(NSModalResponseOK);
    expect(r, @NO);
    NSImage *image = [NSImage new];
    image.TIFFRepresentation = [@"TIFF" dataUsingEncoding:NSUTF8StringEncoding];
    taker.outputImage = image;
    NSUInteger baseline = folders().count;
    for (int i = 0; i < 2; ++i) {
        r = photo(i);
        grant();
        respondToPicture(NSModalResponseOK);
        endPicture(NSModalResponseOK);
        endPicture(NSModalResponseCancel);
        CHECK(!r.count);
        flush();
        collect(r);
        CHECK(r.count == 1 && !r.error && [r.value isKindOfClass:NSString.class]);
        if (!r.value) return;
        NSString *folder = [r.value stringByDeletingLastPathComponent];
        CHECK([folder.stringByDeletingLastPathComponent isEqual:NSTemporaryDirectory()]);
        CHECK([[r.value lastPathComponent] isEqual:@"photo.jpg"]);
        NSFileManager *fs = NSFileManager.defaultManager;
        CHECK([[[fs attributesOfItemAtPath:folder error:NULL] objectForKey:NSFilePosixPermissions] intValue] == 0700);
        NSData *jpeg = [NSData dataWithContentsOfFile:r.value];
        CHECK(jpeg.length > 500 && [jpeg isEqual:[NSData dataWithContentsOfFile:i ? @"2048x1024.fixture" : @"640x320.fixture"]]);
        CHECK(!sources && !frames && folders().count == baseline + 1);
        CHECK([fs removeItemAtPath:folder error:NULL]);
    }
    CHECK(fullImages == 1 && thumbnails == 1 && encodes == 2);
    for (int i = 0; i < 7; ++i) {
        taker.outputImage = i == 0 ? nil : image;
        noSource = i == 1;
        noImage = i == 2;
        throwImage = i == 3;
        failEncoding = i == 4;
        throwEncoding = i == 5;
        malformed = i == 6;
        r = photo(NO);
        grant();
        respondToPicture(NSModalResponseOK);
        flush();
        reject(r, @"photo");
        CHECK(!sources && !frames && folders().count == baseline);
    }
    malformed = NO;
    drain();
#ifdef SURFACE_TEST_SHUTDOWN
    for (int stage = 0; stage < 4; ++stage) {
        r = photo(NO);
        CaptureAccess reply = captureAccess;
        if (stage) grant();
        if (stage >= 2) respondToPicture(NSModalResponseOK);
        // Leave the encoded photo queued for delivery on the main thread.
        if (stage == 3) {
            for (Scheduled *item in [tasks copy]) if (!item.delay && item.queue != mainQueue) runTask(item);
            CHECK(folders().count == baseline + 1);
        }
        if (!stage) currentQueue = [NSObject new];
        surface_plugin_shutdown();
        surface_plugin_shutdown();
        currentQueue = mainQueue;
        reply(YES);
        endPicture(NSModalResponseOK);
        drain();
        reject(r, @"closed");
        CHECK(!sources && !frames && !window.attachedSheet && folders().count == baseline);
    }
    r = photo(NO);
    grant();
    respondToPicture(NSModalResponseCancel);
    expect(r, @NO);
#else
    CHECK(!"Missing camera shutdown");
#endif
}
