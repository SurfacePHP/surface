#import <Foundation/Foundation.h>
#define UIApplicationDidEnterBackgroundNotification @"EnteredBackground"
#define UIApplicationDidBecomeActiveNotification @"BecameActive"
#define UIApplicationWillTerminateNotification @"WillTerminate"
enum { UIModalPresentationFullScreen = 0 };
enum { UIApplicationStateActive, UIApplicationStateInactive, UIApplicationStateBackground };
typedef void (^URLResult)(BOOL);
static URLResult urlReply;
static NSURL *openedURL;
static BOOL throwOpenURL;
#ifdef SURFACE_TEST_SHORTCUTS
@interface UIApplicationShortcutItem : NSObject
@property(nonatomic, copy) NSString *type, *localizedTitle;
@end
static BOOL noItem, ignoreItems, throwItems;
@implementation UIApplicationShortcutItem
- (instancetype)initWithType:(NSString *)type localizedTitle:(NSString *)title localizedSubtitle:(id)subtitle
                        icon:(id)icon userInfo:(id)info {
    CHECK(currentQueue == mainQueue && !subtitle && !icon && !info);
    if (noItem) return nil;
    if ((self = [super init])) {
        self.type = type;
        self.localizedTitle = title;
    }
    return self;
}
@end
@interface UISceneConnectionOptions : NSObject
@property(nonatomic, strong) UIApplicationShortcutItem *shortcutItem;
@end
@implementation UISceneConnectionOptions
@end
#endif
@class UIWindow, UIScene;
@interface UIApplication : NSObject
@property(nonatomic) NSInteger applicationState;
@property(nonatomic, copy) NSArray<UIWindow *> *windows;
@property(nonatomic, copy) NSSet<UIScene *> *connectedScenes;
#ifdef SURFACE_TEST_SHORTCUTS
@property(nonatomic, copy) NSArray<UIApplicationShortcutItem *> *shortcutItems;
#endif
@end
@implementation UIApplication
#ifdef SURFACE_TEST_SHORTCUTS
- (void)setShortcutItems:(NSArray<UIApplicationShortcutItem *> *)items {
    CHECK(currentQueue == mainQueue && items.count <= 4);
    if (throwItems) [NSException raise:@"Unavailable" format:@"Private shortcut label"];
    if (!ignoreItems) _shortcutItems = [items copy];
}
#endif
+ (instancetype)sharedApplication {
    static UIApplication *instance;
    if (!instance) instance = [self new];
    return instance;
}
- (void)openURL:(NSURL *)url options:(NSDictionary *)options completionHandler:(URLResult)reply {
    if (throwOpenURL) [NSException raise:@"URL" format:@"Unavailable"];
    openedURL = url;
    urlReply = reply;
}
@end

@interface UIPasteboard : NSObject
@property(nonatomic, copy) NSString *string;
@end
static UIPasteboard *board;
@implementation UIPasteboard
+ (instancetype)generalPasteboard { return board; }
@end

@class UIView;
#ifdef SURFACE_TEST_NATIVE_MAPS
@class UIViewController, UIPresentationController;
@protocol UIAdaptivePresentationControllerDelegate <NSObject>
- (void)presentationControllerDidDismiss:(UIPresentationController *)controller;
@end
@interface UIPresentationController : NSObject
@property(nonatomic, weak) UIViewController *presentedViewController;
@property(nonatomic, weak) id<UIAdaptivePresentationControllerDelegate> delegate;
@end
@implementation UIPresentationController
@end
enum { UIBarButtonSystemItemDone = 0 };
@interface UIBarButtonItem : NSObject
@property(nonatomic, weak) id target;
@property(nonatomic) SEL action;
@end
@implementation UIBarButtonItem
- (instancetype)initWithBarButtonSystemItem:(NSInteger)kind target:(id)target action:(SEL)action {
    CHECK(kind == UIBarButtonSystemItemDone);
    if ((self = [super init])) { self.target = target; self.action = action; }
    return self;
}
@end
@interface UINavigationItem : NSObject
@property(nonatomic, strong) UIBarButtonItem *rightBarButtonItem;
@end
@implementation UINavigationItem
@end
#endif
@interface UIViewController : NSObject
@property(nonatomic, strong) UIView *view;
@property(nonatomic, strong) UIViewController *presentedViewController;
@property(nonatomic, weak) UIViewController *presentingViewController;
@property(nonatomic) NSInteger modalPresentationStyle;
@property(nonatomic) BOOL modalInPresentation;
@property(nonatomic, getter=isBeingDismissed) BOOL beingDismissed;
@property(nonatomic, copy) void (^dismissed)(void);
@property(nonatomic) unsigned dismissals;
#ifdef SURFACE_TEST_NATIVE_MAPS
@property(nonatomic, copy) NSString *title;
@property(nonatomic, strong) UINavigationItem *navigationItem;
@property(nonatomic, strong) UIPresentationController *presentationController;
#endif
- (void)viewDidLoad;
- (void)viewDidLayoutSubviews;
- (void)viewDidAppear:(BOOL)animated;
@end
static UIViewController *testWindow;
static BOOL refusePresentation, throwPresentation, delayDismissal, delayPresentation;
static void (^presented)(void);
@implementation UIViewController
#ifdef SURFACE_TEST_NATIVE_MAPS
- (instancetype)init {
    if ((self = [super init])) {
        self.navigationItem = [UINavigationItem new];
        self.presentationController = [UIPresentationController new];
        self.presentationController.presentedViewController = self;
    }
    return self;
}
#endif
- (void)viewDidLoad {}
- (void)viewDidLayoutSubviews {}
- (void)viewDidAppear:(BOOL)animated {}
- (void)presentViewController:(UIViewController *)child animated:(BOOL)animated completion:(void (^)(void))done {
    if (throwPresentation) [NSException raise:@"Provider" format:@"Cannot present"];
    if (self.presentedViewController || refusePresentation) return;
    self.presentedViewController = child;
    child.presentingViewController = self;
    if (delayPresentation) presented = done;
    else if (done) done();
}
- (void)dismissViewControllerAnimated:(BOOL)animated completion:(void (^)(void))done {
    self.dismissals++;
    if (self.presentingViewController.presentedViewController == self)
        self.presentingViewController.presentedViewController = nil;
    self.presentingViewController = nil;
    if (delayDismissal) self.dismissed = done;
    else if (done) done();
}
@end
@protocol UINavigationControllerDelegate <NSObject>
@end
@interface UINavigationController : UIViewController
@property(nonatomic, strong) UIViewController *topViewController;
@end
@implementation UINavigationController
- (instancetype)initWithRootViewController:(UIViewController *)root {
    if ((self = [super init])) self.topViewController = root;
    return self;
}
@end

enum { UISceneActivationStateForegroundActive = 0, UISceneActivationStateBackground = 2 };
@interface UIScene : NSObject
@property(nonatomic) NSInteger activationState;
@end
@implementation UIScene
@end
@interface UIWindowScene : UIScene
@property(nonatomic, copy) NSArray<UIWindow *> *windows;
@property(nonatomic) NSInteger interfaceOrientation;
@end
@implementation UIWindowScene
@end
#ifdef GNUSTEP
typedef NSSize CGSize;
typedef NSPoint CGPoint;
typedef NSRect CGRect;
#define CGPointZero NSZeroPoint
#define CGSizeMake NSMakeSize
#define CGRectMake NSMakeRect
#define CGRectGetMidX NSMidX
#define CGRectGetMidY NSMidY
#define CGRectGetWidth NSWidth
#define CGRectIsEmpty NSIsEmptyRect
#endif
#ifdef SURFACE_TEST_SCREENSHOTS
#define UIScreenCapturedDidChangeNotification @"Recorded"
@interface UIScreen : NSObject
@property(nonatomic, getter=isCaptured) BOOL captured;
@property(nonatomic) CGFloat scale;
@end
@implementation UIScreen
- (instancetype)init { if ((self = [super init])) self.scale = 1; return self; }
@end
#ifdef GNUSTEP
#define NSDataWritingFileProtectionComplete 0
#endif
static BOOL drawFails, drawRaises;
#endif
@interface UIWindow : NSObject
@property(nonatomic) BOOL isKeyWindow, hidden;
@property(nonatomic, strong) UIViewController *rootViewController;
@property(nonatomic, weak) UIWindowScene *windowScene;
#ifdef SURFACE_TEST_SCREENSHOTS
@property(nonatomic) CGRect bounds;
@property(nonatomic, strong) UIScreen *screen;
#endif
@end
@implementation UIWindow
#ifdef SURFACE_TEST_SCREENSHOTS
- (BOOL)drawViewHierarchyInRect:(CGRect)rect afterScreenUpdates:(BOOL)updates {
    CHECK(currentQueue == mainQueue && updates && rect.size.width == 360 && rect.size.height == 760);
    if (drawRaises) [NSException raise:@"Render" format:@"Private screen details"];
    return !drawFails;
}
#endif
@end

#ifndef SURFACE_TEST_BRIDGE
UIViewController *surface_apple_presenter(void) {
    return testWindow.presentedViewController ? nil : testWindow;
}
#endif

@protocol UIDocumentPickerDelegate <NSObject>
- (void)documentPickerWasCancelled:(id)controller;
- (void)documentPicker:(id)controller didPickDocumentsAtURLs:(NSArray *)urls;
@end

#if defined(SURFACE_TEST_CAMERA) || defined(SURFACE_TEST_SCREENSHOTS)
#import "Camera.h"
#endif
#if defined(SURFACE_TEST_SHARE) || defined(SURFACE_TEST_QR_SCANNER) || defined(SURFACE_TEST_NATIVE_MAPS) \
        || defined(SURFACE_TEST_SCREENSHOTS) || defined(SURFACE_TEST_ADMOB)
#import "Views.h"
#endif
@interface UIDocumentPickerViewController : UIViewController
@property(nonatomic, weak) id<UIDocumentPickerDelegate> delegate;
@property(nonatomic) BOOL allowsMultipleSelection, copyFiles;
@property(nonatomic, copy) NSArray *types;
@end
@implementation UIDocumentPickerViewController
- (instancetype)initForOpeningContentTypes:(NSArray *)types asCopy:(BOOL)asCopy {
    if ((self = [super init])) {
        self.types = types;
        self.copyFiles = asCopy;
    }
    return self;
}
@end
