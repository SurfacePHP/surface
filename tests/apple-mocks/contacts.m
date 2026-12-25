static Reply *pickPhone(void) {
    Reply *reply = call(@"pick", @{});
    flush();
    return reply;
}
static NSDictionary *contactFields(BOOL wait) {
    return @{@"name":@"Тест Ω", @"phone":@"+12025550142", @"email":@"test@example.invalid",
             @"waitForResult":@(wait)};
}
static Reply *editContact(BOOL wait) {
    Reply *reply = call(@"add", contactFields(wait));
    flush();
    return reply;
}
static CNContactViewController *contactEditor(void) {
    UINavigationController *nav = (id)testWindow.presentedViewController;
    CNContactViewController *editor = (id)nav.topViewController;
    CHECK(nav.modalInPresentation && editor.delegate);
    CHECK([editor.contact.givenName isEqual:@"Тест Ω"]);
    CHECK([editor.contact.phoneNumbers.firstObject.label isEqual:CNLabelPhoneNumberMobile]);
    CHECK([((CNPhoneNumber *)editor.contact.phoneNumbers.firstObject.value).stringValue isEqual:@"+12025550142"]);
    CHECK([editor.contact.emailAddresses.firstObject.value isEqual:@"test@example.invalid"]);
    return editor;
}
static void test(void) {
    reject(pickPhone(), @"unavailable");
    testWindow = [UIViewController new];
    refusePresentation = YES;
    Reply *refused = pickPhone();
    reject(refused, @"unavailable");
    if (!refused.count) return;
    throwPresentation = YES;
    reject(editContact(NO), @"unavailable");
    throwPresentation = refusePresentation = NO;
    for (NSString *name in @[@"name", @"phone", @"email", @"waitForResult"]) {
        NSMutableDictionary *args = [contactFields(YES) mutableCopy];
        args[name] = [name isEqual:@"email"] || [name isEqual:@"waitForResult"] ? (id)@1 : @"  ";
        reject(call(@"add", args), @"Invalid");
    }
    CHECK(!testWindow.presentedViewController);
    Reply *first = pickPhone();
    CNContactPickerViewController *picker = (id)testWindow.presentedViewController;
    id<CNContactPickerDelegate> old = picker.delegate;
    CHECK(old && [picker.displayedPropertyKeys isEqual:@[CNContactPhoneNumbersKey]]);
    reject(editContact(YES), @"busy");
    [old contactPickerDidCancel:[CNContactPickerViewController new]];
    CHECK(!first.count);
    [picker dismissViewControllerAnimated:NO completion:nil];
    [old contactPickerDidCancel:picker];
    expect(first, nil);
    CHECK(!picker.delegate);
    Reply *again = pickPhone();
    [old contactPickerDidCancel:picker];
    CHECK(!again.count);
    CNContactProperty *property = [CNContactProperty new];
    property.contact = [CNContact new];
    property.contact.givenName = @"Имя Ω";
    property.value = [CNPhoneNumber phoneNumberWithStringValue:@"+12025550143"];
    property.key = CNContactPhoneNumbersKey;
    picker = (id)testWindow.presentedViewController;
    id<CNContactPickerDelegate> owner = picker.delegate;
    [picker dismissViewControllerAnimated:NO completion:nil];
    [owner contactPicker:picker didSelectContactProperty:property];
    [owner contactPickerDidCancel:picker];
    expect(again, @{@"name":@"Имя Ω", @"phone":@"+12025550143"});
    CHECK(!picker.delegate);
    for (id value in @[@"string", [CNPhoneNumber phoneNumberWithStringValue:@" \n"], NSNull.null]) {
        Reply *invalid = pickPhone();
        picker = (id)testWindow.presentedViewController;
        property.value = value;
        [picker.delegate contactPicker:picker didSelectContactProperty:property];
        reject(invalid, @"phone");
    }
    Reply *formatter = pickPhone();
    picker = (id)testWindow.presentedViewController;
    throwFormatter = YES;
    property.value = [CNPhoneNumber phoneNumberWithStringValue:@"+12025550143"];
    [picker.delegate contactPicker:picker didSelectContactProperty:property];
    reject(formatter, @"phone");
    throwFormatter = NO;
    Reply *aborted = pickPhone();
    picker = (id)testWindow.presentedViewController;
    [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationDidEnterBackgroundNotification object:nil];
    expect(aborted, nil);
    CHECK(!picker.delegate && !picker.presentingViewController);
    drain();
    Reply *stuck = pickPhone();
    fire(240);
    reject(stuck, @"timed out");
    CHECK(!testWindow.presentedViewController);

    Reply *handoff = editContact(NO);
    expect(handoff, @YES);
    CNContactViewController *editor = contactEditor();
    id<CNContactViewControllerDelegate> previous = editor.delegate;
    reject(pickPhone(), @"busy");
    [previous contactViewController:editor didCompleteWithContact:nil];
    CHECK(!testWindow.presentedViewController && !editor.delegate);
    Reply *save = editContact(YES);
    [previous contactViewController:editor didCompleteWithContact:[CNContact new]];
    CHECK(!save.count);
    editor = contactEditor();
    previous = editor.delegate;
    [previous contactViewController:[CNContactViewController new] didCompleteWithContact:nil];
    CHECK(!save.count);
    delayDismissal = YES;
    [previous contactViewController:editor didCompleteWithContact:editor.contact];
    [previous contactViewController:editor didCompleteWithContact:nil];
    flush();
    expect(save, @"saved");
    CHECK(!editor.delegate && !testWindow.presentedViewController);
    delayDismissal = NO;
    Reply *cancel = editContact(YES);
    editor = contactEditor();
    [editor.delegate contactViewController:editor didCompleteWithContact:nil];
    expect(cancel, @"unconfirmed");
    drain();
    // Expiring a request must never discard text the user is still editing.
    Reply *expired = editContact(YES);
    editor = contactEditor();
    fire(240);
    reject(expired, @"unconfirmed");
    CHECK(editor.delegate && testWindow.presentedViewController);
    [editor.delegate contactViewController:editor didCompleteWithContact:editor.contact];
    CHECK(!testWindow.presentedViewController && !editor.delegate && expired.count == 1);
    Reply *retry = pickPhone();
    picker = (id)testWindow.presentedViewController;
    [picker.delegate contactPickerDidCancel:picker];
    expect(retry, nil);
}
