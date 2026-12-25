#import "SurfaceApplePlugin.h"
#if TARGET_OS_IOS
#import <objc/runtime.h>

static NSString *launch;

static BOOL shortcutText(NSString *text) {
    return [text isKindOfClass:NSString.class] &&
        [text stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length;
}

@interface SurfaceShortcutActions : NSObject
@end
@implementation SurfaceShortcutActions
- (void)windowScene:(UIWindowScene *)scene performActionForShortcutItem:(UIApplicationShortcutItem *)item
  completionHandler:(void (^)(BOOL))complete {
    BOOL accepted = shortcutText(item.type);
    if (accepted) launch = [item.type copy];
    complete(accepted);
}
@end

// Called while NSH configures its own scene delegate, before UIKit queries it.
void surface_register_shortcuts(Class delegate, UISceneConnectionOptions *options) {
    SEL action = @selector(windowScene:performActionForShortcutItem:completionHandler:);
    Method method = class_getInstanceMethod(SurfaceShortcutActions.class, action);
    class_addMethod(delegate, action, method_getImplementation(method), method_getTypeEncoding(method));
    if (shortcutText(options.shortcutItem.type)) launch = [options.shortcutItem.type copy];
}
#endif

SURFACE_APPLE_PLUGIN(shortcuts, ^(NSString *op, NSDictionary *args, SurfaceCompletion done) {
#if TARGET_OS_IOS
    UIApplication *app = UIApplication.sharedApplication;
    if ([op isEqualToString:@"take"]) { NSString *item = launch; launch = nil; done(item, nil); return; }
    if ([op isEqualToString:@"pin"]) { done(@NO, nil); return; }
    if ([op isEqualToString:@"ids"]) { done([app.shortcutItems valueForKey:@"type"] ?: @[], nil); return; }
    NSString *key = args[@"id"], *label = args[@"label"];
    BOOL add = [op isEqualToString:@"set"];
    if ((!add && ![op isEqualToString:@"remove"]) || !shortcutText(key) || (add && !shortcutText(label))) {
        done(nil, @"Invalid shortcut"); return;
    }
    NSMutableArray *items = [NSMutableArray new];
    for (UIApplicationShortcutItem *item in app.shortcutItems)
        if (![item.type isEqualToString:key]) [items addObject:item];
    @try {
        if (add) {
            if (items.count >= 4) { done(@NO, nil); return; }
            UIApplicationShortcutItem *item = [[UIApplicationShortcutItem alloc] initWithType:key localizedTitle:label
                localizedSubtitle:nil icon:nil userInfo:nil];
            if (!item) { done(nil, @"Shortcut unavailable"); return; }
            [items addObject:item];
        }
        app.shortcutItems = items;
        for (UIApplicationShortcutItem *item in app.shortcutItems) {
            if (![item.type isEqual:key]) continue;
            if (add && [item.localizedTitle isEqual:label]) done(@YES, nil);
            else done(nil, @"Shortcut unavailable");
            return;
        }
        if (add) done(nil, @"Shortcut unavailable");
        else done(@YES, nil);
    } @catch (NSException *exception) {
        done(nil, @"Shortcut unavailable");
    }
#else
    done(nil, @"Shortcuts unavailable on tvOS");
#endif
})
