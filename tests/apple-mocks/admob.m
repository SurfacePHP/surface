static void background(BOOL terminate) {
    [NSNotificationCenter.defaultCenter postNotificationName:terminate ? UIApplicationWillTerminateNotification :
        UIApplicationDidEnterBackgroundNotification object:nil];
    flush();
}
static void initialize(void) {
    Reply *init = call(@"initialize", @{});
    CHECK(!init.count && initialized);
    if (!initialized) return;
    Initialized reply = initialized;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{ reply([GADInitializationStatus new]); reply(nil); });
    flush();
    expect(init, @YES);
    unsigned count = starts;
    expect(call(@"initialize", @{}), @YES);
    CHECK(starts == count);
    drain();
}
static Reply *ad(NSString *op) { return call(op, @{}); }
static void failed(Reply *result, NSString *error) {
    reject(result, error);
    CHECK(!result.value && ![result.error containsString:@"Private"]);
}
static void test(void) {
    testWindow = [UIViewController new];
    testWindow.view = [UIView new];
    failed(ad(@"banner"), @"Initialize");
    Reply *slow = ad(@"initialize");
    Initialized old = initialized;
    failed(ad(@"initialize"), @"progress");
    fire(45);
    failed(slow, @"timed out");
    Reply *pending = ad(@"initialize");
    old([GADInitializationStatus new]);
    flush();
    CHECK(!pending.count);
    initialized(nil);
    drain();
    failed(pending, @"failed");
    pending = ad(@"initialize");
    background(YES);
    if (initialized) initialized([GADInitializationStatus new]);
    drain();
    failed(pending, @"stopped");
    if (failures) return;
    failInit = YES;
    failed(ad(@"initialize"), @"failed");
    failInit = NO;
    initialize();
    failed(ad(@"unknown"), @"Unknown");
    for (id unit in @[@42, NSNull.null, @"", @"bad", @"ca-app-pub-3940256099942544~1458002511",
                       @"ca-app-pub-3940256099942544/2934735716\n", @"ca-app-pub-3940256099942544/293473571６"])
        failed(call(@"banner", @{@"unit":unit}), @"Invalid");
    CHECK(!loads);
    Reply *first = ad(@"banner");
    GADBannerView *view = (id)testWindow.view.child;
    CHECK(view.delegate && [view.adUnitID isEqual:@"ca-app-pub-3940256099942544/2934735716"]);
    id<GADBannerViewDelegate> delegate = view.delegate;
    NSString *custom = @"ca-app-pub-0000000000000000/0000000000";
    Reply *replacement = call(@"banner", @{@"unit":custom});
    failed(first, @"replaced");
    CHECK(!view.delegate && view.removals == 1);
    [delegate bannerViewDidReceiveAd:view];
    [delegate bannerView:view didFailToReceiveAdWithError:problem(1)];
    flush();
    CHECK(!replacement.count);
    view = (id)testWindow.view.child;
    CHECK([view.adUnitID isEqual:custom] && view.delegate);
    [delegate bannerViewDidReceiveAd:view];
    [delegate bannerViewDidReceiveAd:view];
    drain();
    expect(replacement, @YES);
    CHECK(!view.removals);
    background(NO);
    CHECK(view.removals == 1 && !view.delegate && !testWindow.view.child);
    pending = ad(@"banner");
    expect(ad(@"hideBanner"), @YES);
    expect(ad(@"hideBanner"), @YES);
    failed(pending, @"dismissed");
    pending = ad(@"banner");
    drain();
    failed(pending, @"timed out");
    pending = ad(@"banner");
    view = (id)testWindow.view.child;
    [view.delegate bannerView:view didFailToReceiveAdWithError:problem(2)];
    flush();
    failed(pending, @"failed");
    CHECK(!view.delegate && !testWindow.view.child);
    failBanner = YES;
    failed(ad(@"banner"), @"load");
    failBanner = NO;
    missingBanner = YES;
    failed(ad(@"banner"), @"create");
    missingBanner = NO;
    drain();

    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    failed(ad(@"banner"), @"foreground");
    failed(ad(@"interstitial"), @"foreground");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
    for (NSString *op in @[@"interstitial", @"rewarded"]) {
        failLoad = YES;
        failed(ad(op), @"load");
        failLoad = NO;
        pending = ad(op);
        drain();
        failed(pending, @"timed out");
    }
    pending = ad(@"interstitial");
    CHECK([unitID isEqual:@"ca-app-pub-3940256099942544/4411468910"] && loadedAd);
    LoadedAd stale = loadedAd;
    failed(ad(@"rewarded"), @"pending");
    background(NO);
    failed(pending, @"stopped");
    pending = ad(@"interstitial");
    GADInterstitialAd *interstitial = [GADInterstitialAd new];
    stale(interstitial, nil);
    flush();
    CHECK(!interstitial.presented && !pending.count);
    LoadedAd current = loadedAd;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{
        current(interstitial, nil);
        current(nil, problem(3));
    });
    flush();
    CHECK(interstitial.presented && shows == 1 && !pending.count);
    id<GADFullScreenContentDelegate> events = interstitial.fullScreenContentDelegate;
    background(NO);
    CHECK(!pending.count);
    [events adDidDismissFullScreenContent:interstitial];
    [events adDidDismissFullScreenContent:interstitial];
    flush();
    expect(pending, @YES);
    CHECK(!interstitial.fullScreenContentDelegate);
    drain();
    if (failures) return;

    for (int i = 0; i < 5; i++) {
        pending = ad(@"interstitial");
        interstitial = [GADInterstitialAd new];
        failPresent = i == 0;
        cannotPresent = i == 1;
        if (i == 2) UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
        loadedAd(i == 3 ? nil : interstitial, i == 4 ? problem(4) : nil);
        flush();
        failed(pending, i < 2 ? @"present" : i == 2 ? @"foreground" : @"load");
        CHECK(!interstitial.presented && !interstitial.fullScreenContentDelegate);
        failPresent = cannotPresent = NO;
        UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
        drain();
    }
    for (int i = 0; i < 11; i++) {
        pending = ad(@"rewarded");
        CHECK([unitID isEqual:@"ca-app-pub-3940256099942544/1712485313"] && loadedReward);
        GADRewardedAd *reward = [GADRewardedAd new];
        GADAdReward *item = reward.adReward = [GADAdReward new];
        item.type = i == 5 ? nil : i == 8 ? @" " : @"Token";
        item.amount = i == 6 ? NSDecimalNumber.notANumber : [NSDecimalNumber decimalNumberWithString:i == 7 ? @"-1" : @"2"];
        if (i == 4) reward.adReward = nil;
        if (i == 9) item.amount = nil;
        loadedReward(reward, nil);
        loadedReward([GADRewardedAd new], nil);
        flush();
        CHECK(reward.presented && reward.earn && reward.fullScreenContentDelegate);
        if (!reward.earn) return;
        events = reward.fullScreenContentDelegate;
        [events adDidDismissFullScreenContent:interstitial];
        if (i != 0) reward.earn();
        if (i == 1) {
            flush();
            item.type = @"Replaced";
            reward.earn();
        }
        flush();
        CHECK(!pending.count);
        if (i == 2) [events ad:reward didFailToPresentFullScreenContentWithError:problem(5)];
        else if (i == 3) fire(225);
        else if (i == 10) background(YES);
        else [events adDidDismissFullScreenContent:reward];
        flush();
        if (!i) expect(pending, @{@"earned":@NO});
        else if (i == 1) expect(pending, (@{@"earned":@YES, @"amount":@2, @"type":@"Token"}));
        else failed(pending, i == 2 ? @"present" : i == 3 ? @"timed out" : i == 10 ? @"stopped" : @"reward");
        CHECK(!reward.fullScreenContentDelegate);
        reward.earn();
        [events adDidDismissFullScreenContent:reward];
        drain();
        CHECK(pending.count == 1);
    }
    failed(ad(@"banner"), @"Initialize");
    initialize();
    pending = ad(@"banner");
    background(YES);
    failed(pending, @"stopped");
}
