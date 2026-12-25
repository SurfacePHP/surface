#import <Foundation/Foundation.h>
typedef NSInteger NSModalResponse;
enum { NSModalResponseCancel, NSModalResponseOK };
typedef void (^PanelResponse)(NSModalResponse);
@interface NSOpenPanel : NSObject
@property(nonatomic) BOOL canChooseFiles, canChooseDirectories, allowsMultipleSelection;
@property(nonatomic, copy) NSArray *URLs, *allowedContentTypes;
@property(nonatomic, copy) PanelResponse response;
@property(nonatomic) unsigned cancellations;
@end
static NSOpenPanel *testPanel;
static BOOL throwPresentation;
@implementation NSOpenPanel
+ (instancetype)openPanel { return [self new]; }
- (void)beginWithCompletionHandler:(PanelResponse)handler {
    CHECK(NSThread.isMainThread);
    if (throwPresentation) [NSException raise:@"Provider" format:@"Cannot present"];
    testPanel = self;
    self.response = handler;
}
- (void)cancel:(id)sender {
    CHECK(++self.cancellations == 1);
    if (self.response) self.response(NSModalResponseCancel);
}
@end

#define NSPasteboardTypeString @"public.utf8-plain-text"
@interface NSPasteboard : NSObject
@property(nonatomic, copy) NSString *value;
@property(nonatomic) BOOL fail;
@property(nonatomic) unsigned reads, writes;
@end
static NSPasteboard *board;
@implementation NSPasteboard
+ (instancetype)generalPasteboard { CHECK(NSThread.isMainThread); return board; }
- (void)clearContents { self.value = nil; }
- (BOOL)setString:(NSString *)text forType:(NSString *)type {
    CHECK(NSThread.isMainThread && [type isEqual:NSPasteboardTypeString]);
    self.writes++;
    if (self.fail) return NO;
    self.value = text;
    return YES;
}
- (NSString *)stringForType:(NSString *)type {
    CHECK(NSThread.isMainThread && [type isEqual:NSPasteboardTypeString]);
    self.reads++;
    return self.value;
}
@end

enum { NSHapticFeedbackPatternGeneric, NSHapticFeedbackPerformanceTimeNow };
@interface NSHapticFeedbackManager : NSObject
@property(nonatomic) unsigned impacts;
@end
static NSHapticFeedbackManager *feedback;
@implementation NSHapticFeedbackManager
+ (instancetype)defaultPerformer { CHECK(NSThread.isMainThread); return feedback; }
- (void)performFeedbackPattern:(NSInteger)pattern performanceTime:(NSInteger)time {
    CHECK(NSThread.isMainThread && pattern == NSHapticFeedbackPatternGeneric && time == NSHapticFeedbackPerformanceTimeNow);
    ++self.impacts;
}
@end

#if defined(SURFACE_TEST_SHARE) || defined(SURFACE_TEST_CAMERA)
#ifdef GNUSTEP
typedef NSRect CGRect;
#endif
@class NSWindow;
@interface NSView : NSObject
@property(nonatomic, weak) NSWindow *window;
@property(nonatomic) CGRect bounds;
@end
@implementation NSView
@end
@interface NSWindow : NSObject
@property(nonatomic, strong) NSView *contentView;
@property(nonatomic, weak) NSWindow *sheetParent;
@property(nonatomic, strong) NSWindow *attachedSheet;
@property(nonatomic) unsigned ended;
@end
@implementation NSWindow
- (void)endSheet:(NSWindow *)sheet returnCode:(NSModalResponse)code {
    CHECK(currentQueue == mainQueue && sheet && self.attachedSheet == sheet && sheet.sheetParent == self);
    CHECK(code == NSModalResponseCancel);
    ++self.ended;
    self.attachedSheet = nil;
    sheet.sheetParent = nil;
}
@end
@interface NSApplication : NSObject
@property(nonatomic, strong) NSWindow *keyWindow;
@end
@implementation NSApplication
@end
static NSApplication *NSApp;
#endif
#ifdef SURFACE_TEST_SHARE
@class NSSharingServicePicker;
@interface NSSharingService : NSObject
@property(nonatomic, copy) NSString *title;
@end
@implementation NSSharingService
@end
@protocol NSSharingServicePickerDelegate <NSObject>
- (void)sharingServicePicker:(NSSharingServicePicker *)picker didChooseSharingService:(NSSharingService *)service;
@end
@interface NSSharingServicePicker : NSObject
@property(nonatomic, weak) id<NSSharingServicePickerDelegate> delegate;
@property(nonatomic, copy) NSArray *items;
@end
static NSSharingServicePicker *testPicker;
static BOOL invalidActivity;
@implementation NSSharingServicePicker
- (instancetype)initWithItems:(NSArray *)items {
    CHECK(NSThread.isMainThread);
    if (invalidActivity) return nil;
    if ((self = [super init])) self.items = items;
    return self;
}
- (void)showRelativeToRect:(CGRect)rect ofView:(NSView *)view preferredEdge:(NSInteger)edge {
    CHECK(NSThread.isMainThread && view.window == NSApp.keyWindow && self.delegate);
    if (throwPresentation) [NSException raise:@"Provider" format:@"Cannot present"];
    testPicker = self;
}
@end
#endif
