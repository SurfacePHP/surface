#import <Contacts/Contacts.h>
#import <UIKit/UIKit.h>
#define CNContactPhoneNumbersKey @"phoneNumbers"
#define CNLabelPhoneNumberMobile @"mobile"
#define CNLabelHome @"home"
enum { CNContactFormatterStyleFullName = 0 };
@interface CNPhoneNumber : NSObject
@property(nonatomic, copy) NSString *stringValue;
@end
@implementation CNPhoneNumber
+ (instancetype)phoneNumberWithStringValue:(NSString *)value {
    CNPhoneNumber *number = [self new];
    number.stringValue = value;
    return number;
}
@end
@interface CNLabeledValue : NSObject
@property(nonatomic, copy) NSString *label;
@property(nonatomic, strong) id value;
@end
@implementation CNLabeledValue
+ (instancetype)labeledValueWithLabel:(NSString *)label value:(id)value {
    CNLabeledValue *entry = [self new];
    entry.label = label;
    entry.value = value;
    return entry;
}
@end
@interface CNContact : NSObject
@property(nonatomic, copy) NSString *givenName;
@property(nonatomic, copy) NSArray<CNLabeledValue *> *phoneNumbers, *emailAddresses;
@end
@implementation CNContact
@end
@interface CNMutableContact : CNContact
@end
@implementation CNMutableContact
@end
@interface CNContactProperty : NSObject
@property(nonatomic, strong) CNContact *contact;
@property(nonatomic, strong) id value;
@property(nonatomic, copy) NSString *key;
@end
@implementation CNContactProperty
@end
static BOOL throwFormatter;
@interface CNContactFormatter : NSObject
@end
@implementation CNContactFormatter
+ (NSString *)stringFromContact:(CNContact *)person style:(NSInteger)style {
    if (throwFormatter) [NSException raise:@"Provider" format:@"Unavailable name"];
    return person.givenName;
}
@end
@class CNContactPickerViewController, CNContactViewController;
@protocol CNContactPickerDelegate <NSObject>
- (void)contactPickerDidCancel:(CNContactPickerViewController *)picker;
- (void)contactPicker:(CNContactPickerViewController *)picker didSelectContactProperty:(CNContactProperty *)property;
@end
@protocol CNContactViewControllerDelegate <NSObject>
- (void)contactViewController:(CNContactViewController *)controller didCompleteWithContact:(CNContact *)contact;
@end
@interface CNContactPickerViewController : UIViewController
@property(nonatomic, weak) id<CNContactPickerDelegate> delegate;
@property(nonatomic, copy) NSArray *displayedPropertyKeys;
@property(nonatomic, strong) NSPredicate *predicateForEnablingContact, *predicateForSelectionOfContact,
    *predicateForSelectionOfProperty;
@end
@implementation CNContactPickerViewController
@end
@interface CNContactViewController : UIViewController
@property(nonatomic, weak) id<CNContactViewControllerDelegate> delegate;
@property(nonatomic, strong) CNContact *contact;
@end
@implementation CNContactViewController
+ (instancetype)viewControllerForNewContact:(CNContact *)contact {
    CNContactViewController *editor = [self new];
    editor.contact = contact;
    return editor;
}
@end
