static Reply *postAlert(void) {
    return call(@"show", @{@"title":@"Result Ω", @"body":@"Готово"});
}

static void test(void) {
    notifications = [UNUserNotificationCenter new];
    reject(call(@"show", @{@"title":@"Message", @"body":@1}), @"Invalid");
    reject(call(@"show", @{@"title":@" \n", @"body":@"body"}), @"Invalid");
    CHECK(notifications.prompts == 0);
    Reply *denied = postAlert();
    CHECK(notifications.authorization && !denied.count);
    if (!notifications.authorization) return;
    NotifyAccess old = notifications.authorization;
    old(NO, nil);
    old(YES, nil);
    flush();
    expect(denied, @NO);
    CHECK(notifications.adds == 0);
    Reply *error = postAlert();
    notifications.authorization(NO, problem(2));
    flush();
    reject(error, @"authorization");
    CHECK(notifications.adds == 0);
    drain();

    Reply *slow = postAlert();
    old = notifications.authorization;
    fire(120);
    reject(slow, @"timed out");
    Reply *retry = postAlert();
    old(YES, nil);
    flush();
    CHECK(!notifications.adds && !retry.count);
    NotifyAccess allow = notifications.authorization;
    dispatch_async(dispatch_get_global_queue(0, 0), ^{
        allow(YES, nil);
        allow(YES, nil);
        allow(NO, problem(3));
    });
    flush();
    CHECK(notifications.adds == 1 && !retry.count && notifications.posted);
    if (!notifications.posted) return;
    UNNotificationRequest *first = notifications.last;
    CHECK([first.content.title isEqual:@"Result Ω"] && [first.content.body isEqual:@"Готово"] && first.content.sound);
    NotifyPosted sent = notifications.posted;
    sent(nil);
    sent(problem(4));
    flush();
    expect(retry, @YES);
    drain();

    Reply *next = postAlert();
    notifications.authorization(YES, nil);
    flush();
    CHECK(notifications.adds == 2 && ![first.identifier isEqual:notifications.last.identifier]);
    notifications.posted(problem(5));
    flush();
    reject(next, @"schedule");
    drain();
    Reply *stuck = postAlert();
    notifications.authorization(YES, nil);
    flush();
    fire(120);
    reject(stuck, @"timed out");
    notifications.posted(nil);
    flush();
    CHECK(stuck.count == 1);
    drain();
#ifdef SURFACE_TEST_MACOS
    CHECK(notifications.delegate);
    __block unsigned presented = 0;
    [notifications.delegate userNotificationCenter:notifications willPresentNotification:[UNNotification new]
        withCompletionHandler:^(UNNotificationPresentationOptions options) {
            CHECK(options == (UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionSound));
            ++presented;
        }];
    CHECK(presented == 1);
    NSObject *host = [NSObject new];
    notifications.delegate = (id)host;
#else
    Reply *background = postAlert();
    old = notifications.authorization;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    old(YES, nil);
    flush();
    expect(background, @NO);
    CHECK(notifications.adds == 3);
#endif
    notifications.failAccess = YES;
    reject(postAlert(), @"authorization");
    notifications.failAccess = NO;
    notifications.failAdd = YES;
    Reply *failed = postAlert();
    notifications.authorization(YES, nil);
    flush();
    reject(failed, @"schedule");
    notifications.failAdd = NO;
#ifdef SURFACE_TEST_MACOS
    CHECK((id)notifications.delegate == host);
    Reply *closed = postAlert();
    old = notifications.authorization;
    currentQueue = [NSObject new];
    surface_plugin_shutdown();
    surface_plugin_shutdown();
    currentQueue = mainQueue;
    old(YES, nil);
    flush();
    reject(closed, @"closed");
    CHECK(notifications.adds == 3);
#endif
    notifications = nil;
    reject(postAlert(), @"unavailable");
}
