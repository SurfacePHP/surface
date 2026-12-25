#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <ContactsUI/ContactsUI.h>
#define SURFACE_PRESENTATION SurfaceContactSheet
#include "presentation.h"

static BOOL contactField(NSString *value) {
    return [value isKindOfClass:NSString.class] &&
        [value stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length &&
        [value rangeOfString:@"\0"].location == NSNotFound;
}

@interface SurfaceContacts : SurfaceContactSheet <CNContactPickerDelegate, CNContactViewControllerDelegate>
@property(nonatomic, weak) CNContactViewController *editor;
@end

@implementation SurfaceContacts
- (void)detach:(UIViewController *)controller {
    if ([controller isKindOfClass:CNContactPickerViewController.class])
        ((CNContactPickerViewController *)controller).delegate = nil;
    self.editor.delegate = nil;
    self.editor = nil;
}
- (void)contactPickerDidCancel:(CNContactPickerViewController *)picker {
    if (picker && self.sheet == picker) [self finish:nil error:nil];
}
- (void)contactPicker:(CNContactPickerViewController *)picker didSelectContactProperty:(CNContactProperty *)property {
    if (!picker || self.sheet != picker || !self.current) return;
    @try {
        CNPhoneNumber *phone = property.value;
        if ([property.key isEqual:CNContactPhoneNumbersKey] && [phone isKindOfClass:CNPhoneNumber.class] &&
            contactField(phone.stringValue) && property.contact) {
            NSString *name = [CNContactFormatter stringFromContact:property.contact style:CNContactFormatterStyleFullName];
            [self finish:@{@"name":name ?: @"", @"phone":phone.stringValue} error:nil];
            return;
        }
    } @catch (NSException *exception) {
        // A restricted provider can fail to supply requested properties.
    }
    [self finish:nil error:@"Cannot read selected phone number"];
}
- (void)contactViewController:(CNContactViewController *)controller didCompleteWithContact:(CNContact *)contact {
    if (controller && self.editor == controller) [self finish:contact ? @"saved" : @"unconfirmed" error:nil];
}
@end
#endif

SURFACE_APPLE_PLUGIN(contacts, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    BOOL pick = [op isEqual:@"pick"];
    NSNumber *wait = args[@"waitForResult"];
    if (!pick && (![op isEqual:@"add"] || !contactField(args[@"name"]) || !contactField(args[@"phone"]) ||
        ![args[@"email"] isKindOfClass:NSString.class] || ![wait isKindOfClass:NSNumber.class] ||
        CFGetTypeID((__bridge CFTypeRef)wait) != CFBooleanGetTypeID())) {
        done(nil, @"Invalid contact"); return;
    }
    SurfaceContacts *request = [SurfaceContacts begin:done];
    if (!request) return;
    @try {
        if (pick) {
            CNContactPickerViewController *picker = [CNContactPickerViewController new];
            picker.displayedPropertyKeys = @[CNContactPhoneNumbersKey];
            picker.predicateForEnablingContact = [NSPredicate predicateWithFormat:@"phoneNumbers.@count > 0"];
            picker.predicateForSelectionOfContact = [NSPredicate predicateWithValue:NO];
            picker.predicateForSelectionOfProperty = [NSPredicate predicateWithFormat:@"key == %@", CNContactPhoneNumbersKey];
            picker.delegate = request;
            picker.modalInPresentation = YES;
            [request present:picker handoff:NO];
            return;
        }
        CNMutableContact *entry = [CNMutableContact new];
        entry.givenName = args[@"name"];
        entry.phoneNumbers = @[[CNLabeledValue labeledValueWithLabel:CNLabelPhoneNumberMobile
            value:[CNPhoneNumber phoneNumberWithStringValue:args[@"phone"]]]];
        if ([args[@"email"] length])
            entry.emailAddresses = @[[CNLabeledValue labeledValueWithLabel:CNLabelHome value:args[@"email"]]];
        CNContactViewController *editor = [CNContactViewController viewControllerForNewContact:entry];
        if (!editor) { [request finish:nil error:@"Contact editor unavailable"]; return; }
        request.editor = editor;
        request.editing = YES;
        editor.delegate = request;
        UINavigationController *nav = [[UINavigationController alloc] initWithRootViewController:editor];
        nav.modalInPresentation = YES;
        [request present:nav handoff:!wait.boolValue];
    } @catch (NSException *exception) {
        [request finish:nil error:@"Contact UI unavailable"];
    }
#else
    done(nil, @"Contact UI unavailable on tvOS");
#endif
})
