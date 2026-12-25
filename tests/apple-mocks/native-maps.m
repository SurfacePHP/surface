static Reply *mapRequest(NSString *op, id latitude, id longitude, id zoom, id label) {
    Reply *reply = call(op, @{@"latitude":latitude, @"longitude":longitude, @"zoom":zoom, @"label":label});
    flush();
    return reply;
}
static Reply *openMap(void) { return mapRequest(@"open", @48.25, @-78.5, @14, @"Точка"); }
static Reply *search(id query) { return call(@"search", @{@"query":query}); }
static void test(void) {
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    expect(mapRequest(@"show", @90, @-180, @0, @"Место"), @YES);
    CHECK([openedMap.name isEqual:@"Место"] && openedMap.placemark.coordinate.latitude == 90 &&
          openedMap.placemark.coordinate.longitude == -180 && !openedMap.options.count);
    refuseMap = YES;
    expect(call(@"directions", @{@"latitude":@12, @"longitude":@34}), @NO);
    CHECK([openedMap.options isEqual:@{MKLaunchOptionsDirectionsModeKey:MKLaunchOptionsDirectionsModeDefault}]);
    refuseMap = NO;
    for (id bad in @[@YES, @-91, @91, @(NAN), @(INFINITY), @"0", NSNull.null])
        reject(mapRequest(@"show", bad, @1, @5, @""), @"Invalid");
    for (id bad in @[@YES, @181, @-181, @(NAN), @"+3", NSNull.null])
        reject(mapRequest(@"directions", @0, bad, @5, @""), @"Invalid");
    for (id bad in @[@"", @"  \t\n", @"x\0y", @1, NSNull.null]) reject(search(bad), @"Invalid");
    refusePresentation = YES;
    Reply *refused = openMap();
    reject(refused, @"unavailable");
    refusePresentation = NO;
    if (failures) return;
    for (id bad in @[@YES, @1, @20, @2.5, @-3, @(NAN), @"5", NSNull.null])
        reject(mapRequest(@"open", @1, @1, bad, @""), @"Invalid");
    reject(mapRequest(@"open", @85.1, @1, @14, @""), @"Invalid");
    reject(mapRequest(@"open", @1, @1, @14, @123), @"Invalid");
    reject(call(@"other", @{}), @"Unknown");
    CHECK(!openedURL && !testWindow.presentedViewController);
    NSString *query = @"Парк & café + #1? x=2";
    Reply *r = search(query);
    CHECK(urlReply && [openedURL.host isEqual:@"maps.apple.com"] && [openedURL.scheme isEqual:@"https"]);
    if (!urlReply) return;
    NSString *uri = openedURL.absoluteString;
    CHECK([uri hasPrefix:@"https://maps.apple.com/?q="] && [uri containsString:@"%2B"] &&
          ![uri containsString:@"&"] && ![uri containsString:@"#"]);
    CHECK([[[uri componentsSeparatedByString:@"?q="].lastObject stringByRemovingPercentEncoding] isEqual:query]);
    URLResult old = urlReply;
    old(YES);
    old(NO);
    drain();
    expect(r, @YES);
    r = search(@"Delayed");
    old = urlReply;
    fire(15);
    reject(r, @"timed out");
    r = search(@"Retry");
    old(YES);
    flush();
    CHECK(!r.count);
    urlReply(NO);
    drain();
    expect(r, @NO);
    for (int i = 0; i < 2; ++i) {
        throwMap = !i;
        missingMap = i;
        reject(mapRequest(@"show", @2, @5, @5, @""), @"unavailable");
        reject(openMap(), @"unavailable");
    }
    missingMap = throwMap = NO;
    throwPresentation = YES;
    reject(openMap(), @"unavailable");
    throwPresentation = NO;
    drain();
    delayPresentation = YES;
    for (int cancel = 0; cancel < 3; ++cancel) {
        Reply *pending = openMap();
        void (^late)(void) = presented;
        CHECK(late && !pending.count);
        reject(openMap(), @"busy");
        if (cancel) {
            [NSNotificationCenter.defaultCenter postNotificationName:cancel == 1 ?
                UIApplicationDidEnterBackgroundNotification : UIApplicationWillTerminateNotification object:nil];
            expect(pending, @NO);
        } else {
            fire(240);
            reject(pending, @"timed out");
        }
        CHECK(!testWindow.presentedViewController);
        if (late) late();
        drain();
    }
    delayPresentation = NO;
    expect(openMap(), @YES);
    UINavigationController *nav = (id)testWindow.presentedViewController;
    SurfaceMap *page = (id)nav.topViewController;
    MKMapView *view = (id)page.view;
    CHECK([view.pin.title isEqual:@"Точка"] && [page.title isEqual:view.pin.title] &&
          view.pin.coordinate.latitude == 48.25 && view.pin.coordinate.longitude == -78.5);
    CHECK(view.region.center.latitude == 48.25 && view.region.center.longitude == -78.5 &&
          fabs(view.region.span.longitudeDelta - 360.0 * 360 / (256 * exp2(14))) < 1e-9);
    CHECK(page.navigationItem.rightBarButtonItem.target == page &&
          sel_isEqual(page.navigationItem.rightBarButtonItem.action, @selector(closeMap)));
    drain();
    CHECK(testWindow.presentedViewController == nav);
    [page closeMap];
    CHECK(!testWindow.presentedViewController && nav.dismissals == 1);
    expect(openMap(), @YES);
    UIViewController *swipe = testWindow.presentedViewController;
    id<UIAdaptivePresentationControllerDelegate> delegate = swipe.presentationController.delegate;
    CHECK(delegate);
    [swipe dismissViewControllerAnimated:YES completion:nil];
    [delegate presentationControllerDidDismiss:swipe.presentationController];
    CHECK(!swipe.presentationController.delegate && swipe.dismissals == 1);
    expect(mapRequest(@"open", @-85.05112878, @180, @2, @""), @YES);
    [delegate presentationControllerDidDismiss:swipe.presentationController];
    [page closeMap];
    CHECK(testWindow.presentedViewController && testWindow.presentedViewController != nav);
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    CHECK(!testWindow.presentedViewController);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(search(@"Place"), @"active");
    reject(mapRequest(@"show", @1, @1, @10, @""), @"active");
    reject(openMap(), @"active");
}
