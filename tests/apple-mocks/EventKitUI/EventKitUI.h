#import <UIKit/UIKit.h>
@interface EKEventStore : NSObject
@end
@implementation EKEventStore
@end
@interface EKEvent : NSObject
@property(nonatomic, strong) EKEventStore *store;
@property(nonatomic, copy) NSString *title, *location, *notes;
@property(nonatomic, strong) NSDate *startDate, *endDate;
@end
@implementation EKEvent
+ (instancetype)eventWithEventStore:(EKEventStore *)store {
    EKEvent *event = [self new];
    event.store = store;
    return event;
}
@end
typedef enum {
    EKEventEditViewActionCanceled,
    EKEventEditViewActionSaved,
    EKEventEditViewActionDeleted,
} EKEventEditViewAction;
@class EKEventEditViewController;
@protocol EKEventEditViewDelegate <NSObject>
- (void)eventEditViewController:(EKEventEditViewController *)editor didCompleteWithAction:(EKEventEditViewAction)action;
@end
@interface EKEventEditViewController : UINavigationController
@property(nonatomic, strong) EKEventStore *eventStore;
@property(nonatomic, strong) EKEvent *event;
@property(nonatomic, weak) id<EKEventEditViewDelegate> editViewDelegate;
@end
@implementation EKEventEditViewController
@end
