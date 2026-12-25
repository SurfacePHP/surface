@interface UIColor : NSObject
@end
@implementation UIColor
+ (instancetype)blackColor { return [self new]; }
@end

@interface CALayer : NSObject
@property(nonatomic) CGRect frame;
@property(nonatomic, strong) CALayer *child;
@end
@implementation CALayer
- (void)addSublayer:(CALayer *)layer { self.child = layer; }
@end

@interface NSLayoutConstraint : NSObject
@end
@implementation NSLayoutConstraint
+ (void)activateConstraints:(NSArray *)constraints {}
- (instancetype)constraintEqualToAnchor:(id)anchor { return self; }
- (instancetype)constraintEqualToAnchor:(id)anchor constant:(CGFloat)value { return self; }
@end

@interface UIView : NSObject
@property(nonatomic) CGRect bounds;
@property(nonatomic, strong) UIColor *backgroundColor;
@property(nonatomic, strong) CALayer *layer;
@property(nonatomic, strong) UIView *child;
@property(nonatomic, weak) UIWindow *window;
@property(nonatomic) BOOL translatesAutoresizingMaskIntoConstraints;
@property(nonatomic, strong) NSLayoutConstraint *centerXAnchor, *bottomAnchor;
@end
@implementation UIView
- (instancetype)init {
    if ((self = [super init])) {
        self.layer = [CALayer new];
        self.bounds = CGRectMake(0, 0, 360, 760);
        self.bottomAnchor = [NSLayoutConstraint new];
        self.centerXAnchor = [NSLayoutConstraint new];
    }
    return self;
}
- (UIView *)safeAreaLayoutGuide { return self; }
- (void)addSubview:(UIView *)view { self.child = view; }
@end

typedef NSInteger UIInterfaceOrientation;
enum {
    UIInterfaceOrientationPortrait, UIInterfaceOrientationPortraitUpsideDown,
    UIInterfaceOrientationLandscapeLeft, UIInterfaceOrientationLandscapeRight,
    UIButtonTypeSystem, UIControlStateNormal, UIControlEventTouchUpInside
};
@interface UIButtonConfiguration : NSObject
@end
@implementation UIButtonConfiguration
+ (instancetype)filledButtonConfiguration { return [self new]; }
@end
@interface UIButton : UIView
@property(nonatomic, strong) UIButtonConfiguration *configuration;
@property(nonatomic, copy) NSString *title;
@property(nonatomic, weak) id target;
@property(nonatomic) SEL action;
@end
@implementation UIButton
+ (instancetype)buttonWithType:(NSInteger)type { return [self new]; }
- (void)setTitle:(NSString *)text forState:(NSInteger)state { self.title = text; }
- (void)addTarget:(id)target action:(SEL)action forControlEvents:(NSInteger)events {
    self.target = target;
    self.action = action;
}
@end

#ifdef SURFACE_TEST_SHARE
typedef NSString *UIActivityType;
typedef void (^ActivityReply)(UIActivityType, BOOL, NSArray *, NSError *);
@interface UIPopoverPresentationController : NSObject
@property(nonatomic, weak) UIView *sourceView;
@property(nonatomic) CGRect sourceRect;
@end
@implementation UIPopoverPresentationController
@end
@interface UIActivityViewController : UIViewController
@property(nonatomic, strong) UIPopoverPresentationController *popoverPresentationController;
@property(nonatomic, copy) NSArray *items;
@property(nonatomic, copy) ActivityReply completionWithItemsHandler;
@end
static BOOL invalidActivity;
@implementation UIActivityViewController
- (instancetype)initWithActivityItems:(NSArray *)items applicationActivities:(NSArray *)options {
    if (invalidActivity) [NSException raise:@"Activity" format:@"Invalid item"];
    if ((self = [super init])) {
        self.items = items;
        self.popoverPresentationController = [UIPopoverPresentationController new];
    }
    return self;
}
@end
#endif
