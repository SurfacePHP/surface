typedef void (^Picked)(NSString *, BOOL, NSError *);
static NSString *const sampleText = @"Дата • Ω";

static Reply *share(NSString *operation, id value) {
    NSString *field = [operation.lowercaseString hasSuffix:@"files"] ? @"paths" : @"text";
    Reply *reply = call(operation, value ? @{field:value} : @{});
    flush();
    return reply;
}

static Picked selection(NSArray *expected) {
#ifdef SURFACE_TEST_MACOS
    NSSharingServicePicker *picker = testPicker;
    id<NSSharingServicePickerDelegate> delegate = picker.delegate;
    CHECK(picker && delegate);
#else
    UIActivityViewController *picker = (id)testWindow.presentedViewController;
    ActivityReply delegate = picker.completionWithItemsHandler;
    CHECK(picker && delegate);
    CHECK(picker.popoverPresentationController.sourceView == testWindow.view);
    CHECK(picker.popoverPresentationController.sourceRect.origin.x == 180 &&
          picker.popoverPresentationController.sourceRect.origin.y == 380);
#endif
    CHECK(picker.items.count == expected.count);
    for (NSUInteger i = 0; i < picker.items.count && i < expected.count; ++i) {
        id item = picker.items[i];
        if ([item isKindOfClass:NSURL.class]) {
            CHECK([[(NSURL *)item path] isEqual:expected[i]]);
            CHECK([[NSData dataWithContentsOfURL:item] isEqual:[sampleText dataUsingEncoding:NSUTF8StringEncoding]]);
        } else CHECK([item isEqual:expected[i]]);
    }
    return ^(NSString *name, BOOL completed, NSError *failure) {
#ifdef SURFACE_TEST_MACOS
        NSSharingService *service = completed ? [NSSharingService new] : nil;
        service.title = name;
        [delegate sharingServicePicker:picker didChooseSharingService:service];
#else
        if (delegate) delegate(name, completed, nil, failure);
#endif
        flush();
    };
}

static void stopSharing(void) {
#ifdef SURFACE_TEST_MACOS
#ifdef SURFACE_TEST_SHUTDOWN
    dispatch_async(dispatch_get_global_queue(0, 0), ^{ surface_plugin_shutdown(); surface_plugin_shutdown(); });
#endif
#else
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
#endif
    flush();
}

static void test(void) {
    Reply *absent = share(@"text", sampleText);
    collect(absent);
    CHECK(absent.count && absent.error);
#ifdef SURFACE_TEST_MACOS
    NSApp = [NSApplication new];
    NSApp.keyWindow = [NSWindow new];
    NSApp.keyWindow.contentView = [NSView new];
    reject(share(@"chooseText", sampleText), @"window");
    NSApp.keyWindow.contentView.window = NSApp.keyWindow;
#else
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
#endif
    Reply *r = share(@"chooseText", sampleText);
    Picked old = selection(@[sampleText]);
    CHECK(!r.count);
    Reply *busy = share(@"chooseText", @"Other");
    collect(busy);
    CHECK(busy.count == 1 && busy.error);
    old(@"Выбор", YES, nil);
    old(nil, NO, nil);
    expect(r, @"Выбор");
    if (failures) return;
    r = share(@"chooseText", @"Next");
    old(@"Late", YES, nil);
    CHECK(!r.count);
    selection(@[@"Next"])(@"ignored", NO, nil);
    expect(r, nil);
    drain();
    r = share(@"chooseText", sampleText);
    old = selection(@[sampleText]);
    fire(240);
    reject(r, @"timed out");
    old(@"Late", YES, nil);
    if (failures) return;
    r = share(@"chooseText", sampleText);
    old = selection(@[sampleText]);
    stopSharing();
#ifdef SURFACE_TEST_MACOS
    reject(r, @"closed");
    CHECK(!testPicker.delegate);
#else
    expect(r, nil);
    CHECK(!testWindow.presentedViewController);
#endif
    old(@"Late", YES, nil);
    drain();
    expect(share(@"text", sampleText), @YES);
    selection(@[sampleText])(@"Sent", YES, nil);
    for (id invalid in @[@123, @"", @"\t", @"a\0b",
        [@"x" stringByPaddingToLength:16385 withString:@"x" startingAtIndex:0]]) {
        reject(share(@"chooseText", invalid), @"text");
    }
    reject(share(@"command", nil), @"operation");
    for (id invalid in @[@0, @[], @[@"relative"], @[@123], @[@"/missing"], @[NSHomeDirectory()]]) {
        r = share(@"chooseFiles", invalid);
        collect(r);
        CHECK(r.count == 1 && r.error);
    }
    NSString *root = NSHomeDirectory();
    NSFileManager *fs = NSFileManager.defaultManager;
    CHECK([fs createDirectoryAtPath:root withIntermediateDirectories:NO attributes:nil error:NULL]);
    NSString *path = [root stringByAppendingPathComponent:@"Файл #1.txt"];
    NSString *second = [root stringByAppendingPathComponent:@"два.txt"];
    for (NSString *file in @[path, second])
        CHECK([sampleText writeToFile:file atomically:YES encoding:NSUTF8StringEncoding error:NULL]);
    NSArray *paths = @[path, second];
    r = share(@"chooseFiles", paths);
    selection(paths)(@"Mail", YES, nil);
    expect(r, @"Mail");
    expect(share(@"files", paths), @YES);
    selection(paths)(nil, NO, nil);
    drain();
#ifndef SURFACE_TEST_MACOS
    NSString *outside = [NSFileManager.defaultManager.currentDirectoryPath stringByAppendingPathComponent:@"Home.txt"];
    CHECK([sampleText writeToFile:outside atomically:YES encoding:NSUTF8StringEncoding error:NULL]);
    NSString *link = [root stringByAppendingPathComponent:@"outside"];
    CHECK([fs createSymbolicLinkAtPath:link withDestinationPath:outside error:NULL]);
    reject(share(@"chooseFiles", @[link]), @"app-private");
    reject(share(@"files", @[outside]), @"app-private");
    r = share(@"chooseText", sampleText);
    selection(@[sampleText])(@"Example", YES, problem(1));
    CHECK(r.error && r.count == 1 && !r.value);
    refusePresentation = YES;
    reject(share(@"chooseText", sampleText), @"unavailable");
    refusePresentation = NO;
    delayPresentation = YES;
    r = share(@"text", sampleText);
    CHECK(!r.count);
    void (^shown)(void) = presented;
    stopSharing();
    if (shown) shown();
    expect(r, @NO);
    delayPresentation = NO;
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(share(@"text", sampleText), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
#endif
    for (int kind = 0; kind < 2; ++kind) {
        throwPresentation = kind == 0;
        invalidActivity = !throwPresentation;
        r = share(@"chooseText", sampleText);
        collect(r);
        CHECK(r.error && r.count == 1);
        invalidActivity = throwPresentation = NO;
    }
    expect(share(@"text", @"Retry"), @YES);
    selection(@[@"Retry"])(nil, NO, nil);
    drain();
}
