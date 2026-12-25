static NSDictionary *calendarFields(BOOL wait) {
    return @{@"title":@"Review Ω", @"start":@1700000000, @"end":@1700003600,
             @"description":@"One hour", @"location":@"Київ", @"waitForResult":@(wait)};
}
static Reply *editEvent(BOOL wait) {
    Reply *reply = call(@"add", calendarFields(wait));
    flush();
    return reply;
}
static EKEventEditViewController *eventEditor(void) {
    EKEventEditViewController *editor = (id)testWindow.presentedViewController;
    CHECK(editor.modalInPresentation && editor.editViewDelegate);
    CHECK(editor.eventStore && editor.eventStore == editor.event.store);
    CHECK([editor.event.title isEqual:@"Review Ω"] && [editor.event.location isEqual:@"Київ"]);
    CHECK([editor.event.notes isEqual:@"One hour"]);
    CHECK(editor.event.startDate.timeIntervalSince1970 == 1700000000);
    CHECK(editor.event.endDate.timeIntervalSince1970 == 1700003600);
    return editor;
}
static void test(void) {
    reject(editEvent(YES), @"unavailable");
    testWindow = [UIViewController new];
    Reply *shown = call(@"show", @{@"timestamp":@978307200});
    CHECK([openedURL.absoluteString isEqual:@"calshow:0"] && urlReply);
    if (!urlReply) return;
    URLResult oldReply = urlReply;
    oldReply(NO);
    oldReply(YES);
    flush();
    expect(shown, @NO);
    drain();
    Reply *hung = call(@"show", @{@"timestamp":@978307201});
    URLResult delayed = urlReply;
    drain();
    reject(hung, @"timed out");
    if (!hung.count) return;
    Reply *retry = call(@"show", @{@"timestamp":@978307202});
    CHECK([openedURL.absoluteString isEqual:@"calshow:2"]);
    delayed(NO);
    urlReply(YES);
    flush();
    expect(retry, @YES);
    throwOpenURL = YES;
    reject(call(@"show", @{@"timestamp":@1}), @"unavailable");
    throwOpenURL = NO;
    for (id stamp in @[@YES, @1.5, @"now", NSNull.null, @9223372036854775807LL])
        reject(call(@"show", @{@"timestamp":stamp}), @"Invalid");
    for (NSString *name in calendarFields(YES)) {
        NSMutableDictionary *args = [calendarFields(YES) mutableCopy];
        args[name] = [name isEqual:@"title"] ? @" \n" : (id)@YES;
        if ([name isEqual:@"waitForResult"]) args[name] = @1;
        reject(call(@"add", args), @"Invalid");
    }
    NSMutableDictionary *bad = [calendarFields(YES) mutableCopy];
    bad[@"end"] = bad[@"start"];
    reject(call(@"add", bad), @"Invalid");
    CHECK(!testWindow.presentedViewController);
    refusePresentation = YES;
    reject(editEvent(YES), @"unavailable");
    refusePresentation = NO;
    throwPresentation = YES;
    reject(editEvent(NO), @"unavailable");
    throwPresentation = NO;
    delayPresentation = YES;
    Reply *handoff = editEvent(NO);
    EKEventEditViewController *first = eventEditor();
    CHECK(!handoff.count && presented);
    if (!presented) return;
    Task visible = presented;
    visible();
    visible();
    expect(handoff, @YES);
    delayPresentation = NO;
    reject(editEvent(YES), @"busy");
    id<EKEventEditViewDelegate> previous = first.editViewDelegate;
    [previous eventEditViewController:first didCompleteWithAction:EKEventEditViewActionCanceled];
    CHECK(!first.editViewDelegate && !testWindow.presentedViewController);
    Reply *save = editEvent(YES);
    EKEventEditViewController *editor = eventEditor();
    id<EKEventEditViewDelegate> owner = editor.editViewDelegate;
    [previous eventEditViewController:first didCompleteWithAction:EKEventEditViewActionSaved];
    [owner eventEditViewController:first didCompleteWithAction:EKEventEditViewActionSaved];
    CHECK(!save.count && editor.editViewDelegate && testWindow.presentedViewController == editor);
    delayDismissal = YES;
    [owner eventEditViewController:editor didCompleteWithAction:EKEventEditViewActionSaved];
    [owner eventEditViewController:editor didCompleteWithAction:EKEventEditViewActionCanceled];
    flush();
    expect(save, @"saved");
    CHECK(!editor.editViewDelegate && !editor.presentingViewController && editor.dismissals == 1);
    delayDismissal = NO;
    Reply *cancel = editEvent(YES);
    editor = eventEditor();
    [editor.editViewDelegate eventEditViewController:editor didCompleteWithAction:EKEventEditViewActionCanceled];
    expect(cancel, @"unconfirmed");
    drain();
    Reply *expired = editEvent(YES);
    editor = eventEditor();
    fire(240);
    reject(expired, @"unconfirmed");
    CHECK(editor.editViewDelegate && editor.presentingViewController);
    [editor.editViewDelegate eventEditViewController:editor didCompleteWithAction:EKEventEditViewActionSaved];
    CHECK(!editor.editViewDelegate && !testWindow.presentedViewController && expired.count == 1);
    Reply *background = editEvent(YES);
    editor = eventEditor();
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    expect(background, @"unconfirmed");
    CHECK(editor.editViewDelegate && testWindow.presentedViewController == editor);
    [editor.editViewDelegate eventEditViewController:editor didCompleteWithAction:EKEventEditViewActionCanceled];
    CHECK(!editor.editViewDelegate && !testWindow.presentedViewController && background.count == 1);
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(editEvent(YES), @"active");
    reject(call(@"show", @{@"timestamp":@1}), @"active");
    CHECK(!testWindow.presentedViewController);
}
