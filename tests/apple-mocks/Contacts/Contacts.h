#import <Foundation/Foundation.h>
typedef NSInteger CNAuthorizationStatus;
typedef NSInteger CNEntityType;
enum {
    CNEntityTypeContacts = 0,
    CNAuthorizationStatusNotDetermined = 0, CNAuthorizationStatusRestricted,
    CNAuthorizationStatusDenied, CNAuthorizationStatusAuthorized, CNAuthorizationStatusLimited,
};
typedef void (^ContactAccess)(BOOL, NSError *);
static ContactAccess contactAccess;
static CNAuthorizationStatus contactStatus;
static unsigned contactPrompts;
@interface CNContactStore : NSObject
@end
@implementation CNContactStore
+ (CNAuthorizationStatus)authorizationStatusForEntityType:(CNEntityType)type {
    CHECK(type == CNEntityTypeContacts);
    return contactStatus;
}
- (void)requestAccessForEntityType:(CNEntityType)type completionHandler:(ContactAccess)reply {
    CHECK(type == CNEntityTypeContacts && currentQueue == mainQueue);
    ++contactPrompts;
    contactAccess = reply;
}
@end
