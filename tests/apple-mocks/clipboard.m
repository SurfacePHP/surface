static void test(void) {
    reject(call(@"readText", @{}), @"unavailable");
    reject(call(@"writeText", @{@"text":@"example"}), @"unavailable");
#ifdef SURFACE_TEST_MACOS
    board = [NSPasteboard new];
#else
    board = [UIPasteboard new];
    UIApplication.sharedApplication.applicationState = UIApplicationStateBackground;
    reject(call(@"readText", @{}), @"active");
    reject(call(@"writeText", @{@"text": @"unseen"}), @"active");
    UIApplication.sharedApplication.applicationState = UIApplicationStateActive;
#endif
    expect(call(@"readText", @{}), nil);
    for (NSString *text in @[@"Привет 👋\n漢字", @"", @"retry"]) {
        expect(call(@"writeText", @{@"text":text}), @YES);
        reject(call(@"writeText", @{@"text":@7}), @"Invalid");
        expect(call(@"readText", @{}), text);
    }
    reject(call(@"replace", @{}), @"clipboard");
#ifdef SURFACE_TEST_MACOS
    CHECK(board.reads == 4 && board.writes == 3);
    board.fail = YES;
    reject(call(@"writeText", @{@"text":@"missed"}), @"write");
    board.fail = NO;
    expect(call(@"writeText", @{@"text":@"ok"}), @YES);
    expect(call(@"readText", @{}), @"ok");
#endif
}
