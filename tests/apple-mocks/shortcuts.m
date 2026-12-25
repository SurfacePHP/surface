@protocol TestActions
- (void)windowScene:(UIWindowScene *)scene performActionForShortcutItem:(UIApplicationShortcutItem *)item
  completionHandler:(void (^)(BOOL))complete;
@end
@interface TestScene : NSObject
@end
@implementation TestScene
@end
static Reply *shortcut(NSString *op, id key, id title) {
    return call(op, @{@"id":key, @"label":title});
}
static void test(void) {
    UIApplication *app = UIApplication.sharedApplication;
    expect(call(@"ids", @{}), @[]);
    expect(call(@"take", @{}), nil);
    UISceneConnectionOptions *options = [UISceneConnectionOptions new];
    options.shortcutItem = [[UIApplicationShortcutItem alloc] initWithType:@"cold" localizedTitle:@"Create"
        localizedSubtitle:nil icon:nil userInfo:nil];
    surface_register_shortcuts(TestScene.class, options);
    expect(call(@"take", @{}), @"cold");
    expect(call(@"take", @{}), nil);
    options.shortcutItem = nil;
    surface_register_shortcuts(TestScene.class, options);
    SEL action = @selector(windowScene:performActionForShortcutItem:completionHandler:);
    TestScene *scene = [TestScene new];
    CHECK([scene respondsToSelector:action]);
    if (![scene respondsToSelector:action]) return;
    id<TestActions> handler = (id)scene;
    __block int callbacks = 0;
    UIApplicationShortcutItem *item = [[UIApplicationShortcutItem alloc] initWithType:@"resume" localizedTitle:@"Resume"
        localizedSubtitle:nil icon:nil userInfo:nil];
    [handler windowScene:[UIWindowScene new] performActionForShortcutItem:item
        completionHandler:^(BOOL ok) { ++callbacks; CHECK(ok); }];
    CHECK(callbacks == 1);
    expect(call(@"take", @{}), @"resume");
    expect(call(@"take", @{}), nil);
    expect(shortcut(@"pin", @"A", @"One"), @NO);
    for (id key in @[@"", @"  \t", @1, NSNull.null]) {
        reject(shortcut(@"set", key, @"ok"), @"Invalid");
        reject(shortcut(@"set", @"ok", key), @"Invalid");
        reject(shortcut(@"remove", key, @""), @"Invalid");
    }
    expect(call(@"ids", @{}), @[]);
    if (failures) return;
    for (NSString *key in @[@"A", @"B", @"C", @"D"]) expect(shortcut(@"set", key, @"Тест"), @YES);
    expect(call(@"ids", @{}), (@[@"A", @"B", @"C", @"D"]));
    expect(shortcut(@"set", @"E", @"fifth"), @NO);
    CHECK(app.shortcutItems.count == 4);
    expect(shortcut(@"set", @"D", @"Changed"), @YES);
    CHECK([app.shortcutItems.lastObject.localizedTitle isEqual:@"Changed"]);
    for (int i = 0; i < 2; ++i) expect(call(@"remove", @{@"id":@"B"}), @YES);
    expect(call(@"ids", @{}), (@[@"A", @"C", @"D"]));
    for (int fail = 0; fail < 3; ++fail) {
        noItem = fail == 0;
        ignoreItems = fail == 1;
        throwItems = fail == 2;
        reject(shortcut(@"set", @"E", @"New"), @"unavailable");
        expect(call(@"ids", @{}), (@[@"A", @"C", @"D"]));
    }
    noItem = throwItems = ignoreItems = NO;
    expect(shortcut(@"set", @"E", @"New"), @YES);
    [handler windowScene:[UIWindowScene new] performActionForShortcutItem:item
        completionHandler:^(BOOL ok) { ++callbacks; CHECK(ok); }];
    item.type = @" ";
    [handler windowScene:[UIWindowScene new] performActionForShortcutItem:item
        completionHandler:^(BOOL ok) { ++callbacks; CHECK(!ok); }];
    CHECK(callbacks == 3);
    expect(call(@"take", @{}), @"resume");
    expect(call(@"take", @{}), nil);
    reject(shortcut(@"other", @"A", @"B"), @"Invalid");
}
